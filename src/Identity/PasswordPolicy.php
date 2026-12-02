<?php

declare(strict_types=1);

namespace Dochazka\Identity;

use Dochazka\Http\Problem;

final readonly class PasswordPolicy
{
    private const MaxBytes = 72;
    private const Requirements = [
        0 => [],
        1 => ['/\p{L}/u', '/\p{Nd}/u'],
        2 => ['/\p{Ll}/u', '/\p{Lu}/u', '/\p{Nd}/u'],
        3 => ['/\p{Ll}/u', '/\p{Lu}/u', '/\p{Nd}/u', '/[\p{P}\p{S}]/u'],
    ];
    private const Instructions = [
        0 => '',
        1 => ' Použijte písmeno a číslici.',
        2 => ' Použijte malé písmeno, velké písmeno a číslici.',
        3 => ' Použijte malé písmeno, velké písmeno, číslici a speciální znak (symbol nebo interpunkci).',
    ];

    private function __construct(private int $minBytes, private int $level) {}

    public static function fromEnvironment(): self
    {
        return new self(
            self::integerSetting('PASSWORD_MIN_LENGTH', 12, 1, self::MaxBytes),
            self::integerSetting('PASSWORD_COMPLEXITY_LEVEL', 0, 0, 3),
        );
    }

    private static function integerSetting(string $name, int $default, int $min, int $max): int
    {
        $raw = getenv($name);
        if ($raw === false || $raw === '') {
            return $default;
        }
        $value = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
        if ($value === false) {
            throw new \InvalidArgumentException("$name musí být celé číslo v rozsahu $min až $max.");
        }
        return $value;
    }

    public function description(): string
    {
        return sprintf('Heslo musí mít %d až %d bajtů v UTF-8.', $this->minBytes, self::MaxBytes)
            . self::Instructions[$this->level];
    }

    public function hash(#[\SensitiveParameter] string $password): string
    {
        if (str_contains($password, "\0")) {
            throw new Problem('Heslo obsahuje nepovolený nulový bajt.');
        }
        $length = strlen($password);
        if ($length < $this->minBytes || $length > self::MaxBytes) {
            throw new Problem($this->description());
        }
        foreach (self::Requirements[$this->level] as $pattern) {
            if (preg_match($pattern, $password) !== 1) {
                throw new Problem($this->description());
            }
        }
        return password_hash($password, PASSWORD_DEFAULT);
    }
}
