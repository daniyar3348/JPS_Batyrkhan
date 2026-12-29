<?php

/**
 * Writes the settings that come from the environment into OJS's config.inc.php.
 *
 * Every other line of the file, comments included, stays as it is, so the settings the installer wrote are
 * kept. A commented-out key (for example "; smtp = On") is switched on in place; a key whose value is not
 * set is commented out again, without its old value. Running it twice gives the same file.
 *
 * Usage: php jps-config.php /var/www/config/config.inc.php
 */

declare(strict_types=1);

const UNSET_KEY = null;

function fail(string $message): never
{
    fwrite(STDERR, "[jps-config] {$message}\n");
    exit(1);
}

function env(string $name, ?string $default = null): ?string
{
    $value = getenv($name);
    return ($value === false || $value === '') ? $default : $value;
}

function required(string $name): string
{
    return env($name) ?? fail("{$name} is not set.");
}

function onOff(string $value): string
{
    return in_array(strtolower($value), ['1', 'on', 'true', 'yes'], true) ? 'On' : 'Off';
}

/** Quotes a value the way OJS's ConfigParser reads it back: inner quotes are not unescaped. */
function iniValue(string $value): string
{
    if ($value === 'On' || $value === 'Off' || preg_match('/^[\w\-\/.:@]+$/', $value)) {
        return $value;
    }
    if (!str_contains($value, '"')) {
        return '"' . $value . '"';
    }
    if (!str_contains($value, "'")) {
        return "'" . $value . "'";
    }
    fail('A value may not contain both kinds of quotes.');
}

/** @return array<string, array<string, ?string>> section => key => value (null: comment the key out) */
function settingsFromEnvironment(): array
{
    $baseUrl = rtrim(required('OJS_BASE_URL'), '/');
    $host = parse_url($baseUrl, PHP_URL_HOST);
    if (!is_string($host) || !preg_match('#^https?://#', $baseUrl)) {
        fail("OJS_BASE_URL must be a full address such as https://journal.example, got: {$baseUrl}");
    }
    $hosts = preg_split('/[\s,]+/', env('OJS_ALLOWED_HOSTS', $host), -1, PREG_SPLIT_NO_EMPTY);

    $mailDriver = env('OJS_MAIL_DRIVER', 'log');
    if (!in_array($mailDriver, ['smtp', 'log', 'sendmail'], true)) {
        fail("OJS_MAIL_DRIVER must be smtp, log or sendmail, got: {$mailDriver}");
    }
    $smtp = $mailDriver === 'smtp';
    $from = env('OJS_MAIL_FROM');

    $settings = [
        'general' => [
            'base_url' => $baseUrl,
            'allowed_hosts' => json_encode(array_values($hosts), JSON_UNESCAPED_SLASHES),
            'time_zone' => env('OJS_TIME_ZONE', 'UTC'),
            'restful_urls' => 'On',
            'trust_x_forwarded_for' => onOff(env('OJS_TRUST_X_FORWARDED_FOR', 'Off')),
        ],
        'database' => [
            'driver' => 'mysqli',
            'host' => env('OJS_DB_HOST', 'db'),
            'username' => required('OJS_DB_USER'),
            'password' => required('OJS_DB_PASSWORD'),
            'name' => required('OJS_DB_NAME'),
        ],
        'files' => [
            'files_dir' => '/var/www/files',
        ],
        'security' => [
            'force_ssl' => onOff(env('OJS_FORCE_SSL', 'Off')),
        ],
        // Scheduled tasks and queued jobs run in their own containers (jps-background), not at the end of
        // visitors' page loads: reminders and e-mails go out on time however quiet the site is.
        'schedule' => [
            'task_runner' => 'Off',
        ],
        'queues' => [
            'job_runner' => 'Off',
        ],
        'email' => [
            'default' => $mailDriver,
            'smtp' => $smtp ? 'On' : UNSET_KEY,
            'smtp_server' => $smtp ? required('OJS_SMTP_SERVER') : UNSET_KEY,
            'smtp_port' => $smtp ? env('OJS_SMTP_PORT', '587') : UNSET_KEY,
            'smtp_auth' => $smtp ? env('OJS_SMTP_AUTH') : UNSET_KEY,
            'smtp_username' => $smtp ? env('OJS_SMTP_USERNAME') : UNSET_KEY,
            'smtp_password' => $smtp ? env('OJS_SMTP_PASSWORD') : UNSET_KEY,
            // Mail goes out from the journal's own address; the sender's address moves to Reply-To.
            // Without this, mail "from" authors at other domains fails their DMARC checks and lands in spam.
            'default_envelope_sender' => $from,
            'force_default_envelope_sender' => $from !== null ? 'On' : UNSET_KEY,
            'force_dmarc_compliant_from' => $from !== null ? 'On' : UNSET_KEY,
            // Recipients see who wrote: "Jane Editor via Journal Name <no-reply@journal>".
            'dmarc_compliant_from_displayname' => $from !== null ? '%n via %s' : UNSET_KEY,
        ],
    ];

    $apiKeySecret = env('OJS_API_KEY_SECRET');
    if ($apiKeySecret !== null) {
        $settings['security']['api_key_secret'] = $apiKeySecret;
    }

    return $settings;
}

/**
 * @param string[] $lines
 * @param array<string, array<string, ?string>> $settings
 * @return string[]
 */
function apply(array $lines, array $settings): array
{
    foreach ($settings as $section => $values) {
        foreach ($values as $key => $value) {
            $lines = setKey($lines, $section, $key, $value);
        }
    }
    return $lines;
}

/**
 * @param string[] $lines
 * @return string[]
 */
function setKey(array $lines, string $section, string $key, ?string $value): array
{
    $start = null;
    $end = count($lines);
    foreach ($lines as $i => $line) {
        if (preg_match('/^\s*\[(\w+)\]/', $line, $m)) {
            if ($start !== null) {
                $end = $i;
                break;
            }
            if ($m[1] === $section) {
                $start = $i;
            }
        }
    }
    if ($start === null) {
        fail("Section [{$section}] is missing from the config file.");
    }

    $active = $commented = null;
    $quotedKey = preg_quote($key, '/');
    for ($i = $start + 1; $i < $end; $i++) {
        if ($active === null && preg_match("/^\\s*{$quotedKey}\\s*=/", $lines[$i])) {
            $active = $i;
        } elseif ($commented === null && preg_match("/^\\s*;\\s*{$quotedKey}\\s*=/", $lines[$i])) {
            $commented = $i;
        }
    }

    if ($value === UNSET_KEY) {
        if ($active !== null) {
            // Drop the old value too: it may be a password.
            $lines[$active] = "; {$key} =\n";
        }
        return $lines;
    }

    $newLine = "{$key} = " . iniValue($value) . "\n";
    if ($active !== null) {
        $lines[$active] = $newLine;
    } elseif ($commented !== null) {
        $lines[$commented] = $newLine;
    } else {
        array_splice($lines, $start + 1, 0, [$newLine]);
    }
    return $lines;
}

$file = $argv[1] ?? fail('Usage: php jps-config.php <config.inc.php>');
$lines = file($file) ?: fail("Cannot read {$file}.");
$updated = apply($lines, settingsFromEnvironment());

if ($updated !== $lines) {
    if (file_put_contents($file, implode('', $updated)) === false) {
        fail("Cannot write {$file}.");
    }
    echo "[jps-config] Applied settings from the environment to {$file}.\n";
}
