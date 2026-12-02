<?php
declare(strict_types=1);

use Dochazka\Http\Problem;
use Dochazka\Identity\PasswordPolicy;

require __DIR__.'/../vendor/autoload.php';

function checkPassword(string $password, bool $expected): void
{
    $policy = PasswordPolicy::fromEnvironment();
    try {
        $accepted = password_verify($password, $policy->hash($password));
    } catch (Problem) {
        $accepted = false;
    }
    if ($accepted !== $expected) {
        throw new RuntimeException('Nesprávné vyhodnocení hesla. '.$policy->description());
    }
}

putenv('PASSWORD_MIN_LENGTH');
putenv('PASSWORD_COMPLEXITY_LEVEL');
checkPassword(str_repeat('a', 11), false);
checkPassword(str_repeat('č', 6), true);
checkPassword(str_repeat('č', 36), true);
checkPassword(str_repeat('č', 36).'a', false);
checkPassword(str_repeat('a', 12)."\0", false);

putenv('PASSWORD_MIN_LENGTH=3');
foreach ([
    0 => ['abc', 'ab'],
    1 => ['č12', '123'],
    2 => ['Čč1', 'čč1'],
    3 => ['Čč1!', 'Čč1 '],
] as $level => [$valid, $invalid]) {
    putenv("PASSWORD_COMPLEXITY_LEVEL=$level");
    checkPassword($valid, true);
    checkPassword($invalid, false);
}
foreach (['PASSWORD_MIN_LENGTH=0', 'PASSWORD_MIN_LENGTH=73', 'PASSWORD_COMPLEXITY_LEVEL=4', 'PASSWORD_COMPLEXITY_LEVEL=x'] as $setting) {
    putenv('PASSWORD_MIN_LENGTH');
    putenv('PASSWORD_COMPLEXITY_LEVEL');
    putenv($setting);
    try {
        PasswordPolicy::fromEnvironment();
    } catch (InvalidArgumentException) {
        continue;
    }
    throw new RuntimeException("Chybná konfigurace prošla: $setting");
}
echo "Password policy OK\n";
