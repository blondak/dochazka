<?php
declare(strict_types=1);

namespace Dochazka\Attendance;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Dochazka\Audit\AuditTrail;
use Dochazka\Http\Problem;
use Dochazka\Identity\Accounts;

final class DuplicateSessions
{
    public function __construct(private Connection $db, private Accounts $accounts, private AuditTrail $audit) {}

    public function preview(array $input): array
    {
        $this->accounts->actor('admin');
        return $this->find($input);
    }

    public function apply(array $input): array
    {
        $actor = $this->accounts->actor('admin');
        $tokens = $input['tokens'] ?? null;
        $reason = trim($input['reason'] ?? '');
        if (!is_array($tokens) || !array_is_list($tokens) || !$tokens || $reason === '' || strlen($reason) > 2000) {
            throw new Problem('Vyberte relace a uveďte důvod změny.');
        }
        $current = [];
        foreach ($this->find($input) as $row) {
            $alternatives = $row['alternatives'];
            unset($row['alternatives']);
            if ($row['state'] !== 'incomplete') $current[$row['token']] = $row;
            foreach ($alternatives as $option) {
                $current[$option['token']] = array_replace($row, ['kept'=>$option['session'], 'state'=>'manual']);
            }
        }
        $changes = [];
        foreach ($tokens as $token) {
            if (!is_string($token) || !isset($current[$token])) {
                throw new Problem('Náhled už neodpovídá evidenci. Načtěte jej znovu.', 409);
            }
            $row = $current[$token];
            $key = $row['employee'].'/'.$row['device'].'/'.$row['session'];
            if (isset($changes[$key])) throw new Problem('Pro každou relaci vyberte jednu změnu.');
            $changes[$key] = $row;
        }
        foreach ($changes as $row) {
            $restore = $row['state'] === 'suppressed';
            if (!$restore && isset($changes[$row['employee'].'/'.$row['device'].'/'.$row['kept']])) {
                throw new Problem('Relaci vybranou k ponechání nelze současně potlačit.');
            }
            $this->db->executeStatement('UPDATE signal_session SET duplicate_of = ?
                WHERE device = ? AND session_key = ? AND sid = (SELECT sid FROM employee WHERE id = ?)',
                [$restore ? null : $row['kept'], $row['device'], $row['session'], $row['employee']]);
            $this->audit->audit($actor['id'], $restore ? 'duplicate-session-restore' : 'duplicate-session-suppress', [
                'employee'=>$row['employee'], 'device'=>$row['device'], 'session'=>$row['session'],
                'kept'=>$row['kept'], 'reason'=>$reason, 'manual'=>$row['state'] === 'manual',
            ]);
        }
        return ['changed'=>count($tokens)];
    }

    private function find(array $input): array
    {
        $from = WorkModels::day($input['from'] ?? '');
        $to = WorkModels::day($input['to'] ?? '');
        if ($to < $from || $from->diff($to)->days > 30 || $to >= new DateTimeImmutable('today', $from->getTimezone())) {
            throw new Problem('Vyberte nejvýše 31 dokončených dnů.');
        }
        $params = ['start'=>$from->format(DATE_ATOM), 'end'=>$to->modify('+1 day')->format(DATE_ATOM)];
        $filter = '';
        if (array_key_exists('employee', $input)) {
            if (!is_int($input['employee']) || $input['employee'] < 1) throw new Problem('Neplatná osoba.');
            $params['employee'] = $input['employee'];
            $filter = 'AND e.id = :employee';
        }
        $records = $this->db->executeQuery(<<<SQL
            SELECT e.id AS employee, e.name, d.id AS device, d.name AS station, ss.session_key AS session,
                ss.first_event, ss.duplicate_of, ss.service_at, stats.events, stats.closed, stats.logout,
                (stats.logout IS NULL OR stats.logout = ss.last_event) AS logout_at_end,
                stats.sleeps, stats.resumes, stats.power_events,
                EXISTS (SELECT FROM signal_session dup WHERE (dup.sid,dup.device,dup.duplicate_of) =
                    (ss.sid,ss.device,ss.session_key)) AS referenced,
                split_part(ss.session_key, '.', 1) AS boot,
                (ss.first_event AT TIME ZONE 'Europe/Prague')::date AS day
            FROM signal_session ss JOIN employee e ON e.sid=ss.sid JOIN device d ON d.id=ss.device
            JOIN LATERAL (
                SELECT count(*) AS events, bool_or(s.kind IN ('logout','gap')) AS closed,
                    count(*) FILTER (WHERE s.kind='sleep') AS sleeps,
                    count(*) FILTER (WHERE s.kind='resume') AS resumes,
                    string_agg(s.kind || ':' || extract(epoch FROM s.happened), ',' ORDER BY s.happened,s.event_id)
                        FILTER (WHERE s.kind IN ('sleep','resume')) AS power_events,
                    max(s.happened) FILTER (WHERE s.kind='logout') AS logout,
                    min(s.happened) FILTER (WHERE s.kind='login') AS login
                FROM signal s WHERE (s.sid,s.device,s.session_key)=(ss.sid,ss.device,ss.session_key)
            ) stats ON stats.login=ss.first_event
            WHERE ss.first_event >= :start AND ss.first_event < :end $filter
                AND NOT EXISTS (SELECT FROM session_repair r WHERE r.sid=ss.sid AND r.device=ss.device
                    AND ss.session_key IN (r.session_key,r.counterpart))
            ORDER BY employee,device,boot,day,ss.first_event,ss.session_key
            SQL, $params);
        $result = $group = [];
        $previous = null;
        foreach ($records->iterateAssociative() as $row) {
            $time = new DateTimeImmutable($row['first_event']);
            $at = (int) $time->format('Uu');
            $key = [$row['employee'], $row['device'], $row['boot'], $row['day']];
            if ($previous !== null && ($key !== $previous || $at - $last > 1000000)) {
                array_push($result, ...self::classify($group));
                $group = [];
            }
            $row['first_event'] = $time->setTimezone($from->getTimezone())->format('Y-m-d\TH:i:s.uP');
            if ($row['logout'] !== null) {
                $row['logout'] = (new DateTimeImmutable($row['logout']))->setTimezone($from->getTimezone())->format(DATE_ATOM);
            }
            $row['microseconds'] = $at;
            $row['windows_key'] = (bool) preg_match('/^[0-9]{1,19}\.0x[0-9a-f]{1,16}$/D', $row['session']);
            $group[] = $row;
            $previous = $key;
            $last = $at;
        }
        array_push($result, ...self::classify($group));
        return $result;
    }

    private static function retainedSession(array $group): ?array
    {
        if (count($group) < 2 || end($group)['microseconds'] - $group[0]['microseconds'] > 1000000) return null;
        foreach ($group as $row) {
            if ($row['service_at'] !== null || !$row['windows_key']) return null;
        }

        $loggedOut = array_filter($group, static fn($row) => $row['logout'] !== null);
        if (count($loggedOut) > 1) return null;
        $mostEvents = max(array_column($group, 'events'));
        $best = $loggedOut ?: array_filter($group, static fn($row) => $row['events'] === $mostEvents);
        if (count($best) > 1 && count($group) > 2) return null;
        $kept = reset($best);
        foreach ($group as $row) {
            if ($row['duplicate_of'] !== null && $row['duplicate_of'] !== $kept['session']) return null;
        }
        return $kept;
    }

    private static function redundant(array $row, array $kept): bool
    {
        if ($row['session'] === $kept['session'] || $row['closed'] || $row['referenced'] || $row['duplicate_of'] !== null) return false;
        if ($row['events'] !== 1 + $row['sleeps'] + $row['resumes']) return false;
        if ($row['power_events'] === null) return true;

        // Windows sends each power event to every open logon ID on this station.
        // The retained timeline must cover the same working interval at payroll precision.
        return $row['power_events'] === $kept['power_events'] && $kept['logout_at_end']
            && $kept['events'] === 1 + $kept['sleeps'] + $kept['resumes'] + (int) ($kept['logout'] !== null)
            && intdiv($kept['microseconds'], 1000000) <= intdiv($row['microseconds'], 1000000);
    }

    private static function classify(array $group): array
    {
        $kept = self::retainedSession($group);
        $candidates = $kept === null ? [] : array_filter($group, static fn($row) => self::redundant($row, $kept));
        $candidateKeys = array_column($candidates, null, 'session');
        $result = [];
        foreach ($group as $row) {
            if ($row['service_at'] !== null || $row['closed'] || ($candidates && $row['session'] === $kept['session'])) continue;
            $anchor = isset($candidateKeys[$row['session']]) ? $kept : null;
            $state = $row['duplicate_of'] !== null ? 'suppressed' : ($anchor ? 'candidate' : 'incomplete');
            $item = [
                'state'=>$state, 'employee'=>$row['employee'], 'name'=>$row['name'],
                'device'=>$row['device'], 'station'=>$row['station'], 'session'=>$row['session'],
                'events'=>$row['events'], 'sleeps'=>$row['sleeps'], 'resumes'=>$row['resumes'],
                'from'=>$row['first_event'], 'kept'=>$row['duplicate_of'] ?? $anchor['session'] ?? null,
                'kept_from'=>$anchor['first_event'] ?? null, 'kept_events'=>$anchor['events'] ?? null,
                'kept_to'=>$anchor['logout'] ?? null,
            ];
            $item['token'] = hash('sha256', json_encode([$item, $row['power_events'], $anchor['power_events'] ?? null], JSON_THROW_ON_ERROR));
            $item['alternatives'] = [];
            if ($state === 'incomplete' && $row['windows_key'] && !$row['referenced']) {
                foreach ($group as $other) {
                    if ($other['session'] === $row['session'] || $other['service_at'] !== null || !$other['windows_key']
                        || $other['duplicate_of'] !== null || abs($other['microseconds'] - $row['microseconds']) > 1000000) continue;
                    $item['alternatives'][] = [
                        'session'=>$other['session'], 'from'=>$other['first_event'], 'to'=>$other['logout'], 'events'=>$other['events'],
                        'token'=>hash('sha256', $item['token'].json_encode($other, JSON_THROW_ON_ERROR)),
                    ];
                }
            }
            $result[] = $item;
        }
        return $result;
    }
}
