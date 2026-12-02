<?php

declare(strict_types=1);

namespace Dochazka\Identity;

use Dochazka\Http\Problem;
use Dochazka\Staff\Employee;
use Dochazka\Staff\OrgUnits;
use Doctrine\ORM\EntityManagerInterface;

final class InitialSetup
{
    public function __construct(
        private OrgUnits $units, private EntityManagerInterface $em,
        #[\SensitiveParameter] private string $token,
        private PasswordPolicy $passwordPolicy,
    ) {}

    public function status(): array
    {
        return [
            'password_requirements' => $this->passwordPolicy->description(),
            'available' => preg_match('/\A[a-f0-9]{64}\z/', $this->token) === 1
                && $this->em->getRepository(Employee::class)->count() === 0,
        ];
    }

    public function create(array $input): array
    {
        if (!$this->status()['available']) {
            throw new Problem('První nastavení již není dostupné.', 409);
        }
        if (!hash_equals($this->token, $input['token'] ?? '')) {
            throw new Problem('Neplatný instalační kód.', 403);
        }

        $name = trim($input['name'] ?? '');
        $login = trim($input['login'] ?? '');
        $password = $input['password'] ?? '';
        if ($name === '' || strlen($name) > 200 || $login === '' || strlen($login) > 200) {
            throw new Problem('Vyplňte jméno a přihlašovací jméno, každé nejvýše 200 bajtů.');
        }
        $this->em->persist(Employee::administrator($login, $name, $this->passwordPolicy->hash($password), $this->units->adminUnit()));
        return ['ok' => true];
    }
}
