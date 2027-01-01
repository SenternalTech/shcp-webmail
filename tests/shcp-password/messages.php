<?php
// SPDX-License-Identifier: MIT
// Driven by messages.sh: argv = <work folder> <port>.
require dirname(__DIR__, 2).'/plugins/shcp_password/shcp.php';
[, $work, $port] = $argv;
foreach (['SUCCESS' => 0, 'ERROR' => 2, 'CONNECT_ERROR' => 3] as $name => $value) { define('PASSWORD_'.$name, $value); }
final class rcube { public static function raise_error($error, $log = false, $terminate = false) {} }
final class rcmail
{
    public $config;
    private static $instance;
    public static function get_instance() { return self::$instance ?? self::$instance = new self(); }
}
rcmail::get_instance()->config = new class($work, $port) {
    public $values;
    public function __construct($work, $port) {
        $this->values = ['shcp_password_token_file' => "$work/token", 'shcp_password_endpoint' => "http://127.0.0.1:$port/api/internal/mail/password"];
    }
    public function get($name, $default = null) { return $this->values[$name] ?? $default; }
};
function same($expected, $actual, string $why): void {
    if ($expected !== $actual) { throw new RuntimeException($why.': expected '.var_export($expected, true).', got '.var_export($actual, true)); }
}
$driver = new rcube_shcp_password();
$save = static function (int $status, $body) use ($driver, $work) {
    file_put_contents("$work/answer", json_encode([$status, is_string($body) ? $body : json_encode($body)]));
    return $driver->save('Old-Password-1', 'New-Password-2', 'box@example.test');
};
$error = static fn (string $message, int $code = PASSWORD_ERROR): array => ['code' => $code, 'message' => $message];
$refusal = static fn (string $message): array => ['success' => false, 'message' => $message];

$_SESSION = ['language' => 'de_DE'];
same($error('Das Postfach ist deaktiviert'), $save(403, $refusal('Das Postfach ist deaktiviert')), "the panel's answer is shown as it is");
$sent = json_decode(file_get_contents("$work/request"), true);
same(['username' => 'box@example.test', 'curpass' => 'Old-Password-1', 'newpass' => 'New-Password-2', 'language' => 'de_DE'], $sent, 'the request');
same($error('Invalid credentials'), $save(400, $refusal('Invalid credentials')), 'a panel that ignores the language still gets its answer through');
same($error('Das Postfach gehört jetzt einem anderen Konto.'), $save(409, $refusal('Das Postfach gehört jetzt einem anderen Konto.')), 'a changed owner is explained');
same(PASSWORD_SUCCESS, $save(200, ['success' => true, 'message' => 'Password updated']), 'a change that worked');

$tooMany = ['de_DE' => 'Zu viele Versuche.', 'de_CH' => 'Zu viele Versuche.', 'es_ES' => 'Demasiados intentos.', 'fr_FR' => 'Trop de tentatives.', 'en_GB' => 'Too many attempts.', 'nl_NL' => 'Too many attempts.', '' => 'Too many attempts.'];
foreach ($tooMany as $language => $start) {
    $_SESSION = '' === $language ? [] : ['language' => $language];
    same($start, substr($save(429, $refusal('Too many requests'))['message'], 0, strlen($start)), "429 in '$language'");
}

$_SESSION = ['language' => 'fr_FR'];
$notSetUp = 'Le changement de mot de passe n’est pas configuré sur ce serveur. Contactez votre fournisseur.';
same($error($notSetUp), $save(403, $refusal('Forbidden')), 'a refused server is no riddle for the reader');
same($error('Le panneau de contrôle n’a pas accepté la modification.'), $save(400, ''), 'a refusal without a reason');
same(PASSWORD_CONNECT_ERROR, $save(500, 'oops')['code'], 'a panel fault');
same([1, 'Choisissez un mot de passe plus long.'], $driver->check_strength('Ab1-xyz'), 'shorter than the panel ever accepts');
same([1, 'Les caractères de contrôle ne sont pas autorisés.'], $driver->check_strength("New-Password\t2"), 'a control character');
// Everything else is the panel's to decide: an administrator sets the length and the strength there.
foreach (['New-Password-2', 'eightchr', 'correct horse battery staple', 'ÉÉÉÉÉÉÉÉ', str_repeat('a', 200)] as $password) {
    same([5, ''], $driver->check_strength($password), "left to the panel: $password");
}
same('reste  du texte', $save(400, $refusal("<script>reste\r\n</script> du <b>texte</b>"))['message'], "markup in the panel's answer is dropped");
rcmail::get_instance()->config->values['shcp_password_token_file'] = '/nonexistent/token';
same($error($notSetUp), $save(200, ''), 'a server without the token file');
rcmail::get_instance()->config->values = ['shcp_password_token_file' => "$work/token", 'shcp_password_endpoint' => 'http://127.0.0.1:1/'];
same($error('Le panneau de contrôle n’a pas répondu. Réessayez dans quelques minutes.', PASSWORD_CONNECT_ERROR), $save(200, ''), 'a panel that is down');

// The rules under the form promise no number and no kind of character.
foreach (['en_US' => 'Choose a long password', 'de_DE' => 'Wählen Sie ein langes Passwort', 'es_ES' => 'Elija una contraseña larga', 'fr_FR' => 'Choisissez un mot de passe long'] as $language => $start) {
    $_SESSION = ['language' => $language];
    $rules = $driver->strength_rules();
    same([2, $start, 0], [count($rules), substr($rules[0], 0, strlen($start)), preg_match('/\d|[<>&]/', implode(' ', $rules))], "the rules in $language");
}

// Every language has every sentence, and none has a number in it.
$texts = (new ReflectionClassConstant(rcube_shcp_password::class, 'TEXTS'))->getValue();
same(['en', 'de', 'es', 'fr'], array_keys($texts), "the panel's languages");
foreach ($texts as $language => $sentences) {
    same(array_keys($texts['en']), array_keys($sentences), "the sentences in $language");
    foreach ($sentences as $key => $sentence) {
        same(0, preg_match('/[%\d]/', $sentence), "$language $key");
    }
}
// Roundcube's own plugin escapes the reason before it shows it.
same(1, substr_count(file_get_contents(dirname(__DIR__, 2).'/plugins/password/password.php'), "rcube::Q(\$message, 'strict', false)"), 'the reason is shown as text');
echo "SHCP_PASSWORD_MESSAGES_OK\n";
