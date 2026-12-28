<?php

/**
 * Shared code for our command-line scripts. They run inside the OJS container and work through OJS's own
 * classes, the way OJS's own tools/*.php do, never through the database directly.
 */

declare(strict_types=1);

namespace Jps;

use APP\core\Application;
use APP\facades\Repo;
use APP\journal\Journal;
use PKP\cliTool\CommandLineTool;
use PKP\core\Core;
use PKP\security\Validation;
use PKP\user\User;
use PKP\userGroup\UserGroup;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

// OJS's command-line bootstrap: loads the application, the database connection and the generic plugins.
require_once '/var/www/html/tools/bootstrap.php';

const JOURNAL_DIR = '/var/www/jps/journal';

function say(string $message): void
{
    echo "[jps] {$message}\n";
}

function fail(string $message): never
{
    fwrite(STDERR, "[jps] {$message}\n");
    exit(1);
}

/**
 * The journal's settings from journal/settings.json, without the "//" comment keys.
 *
 * @return array<string, mixed>
 */
function settings(): array
{
    $file = JOURNAL_DIR . '/settings.json';
    $json = file_get_contents($file);
    if ($json === false) {
        fail("Cannot read {$file}.");
    }
    try {
        $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    } catch (\JsonException $e) {
        fail("{$file} is not valid JSON: {$e->getMessage()}");
    }
    return withoutComments($data);
}

function withoutComments(mixed $value): mixed
{
    if (!is_array($value)) {
        return $value;
    }
    $result = [];
    foreach ($value as $key => $item) {
        if (is_string($key) && str_starts_with($key, '//')) {
            continue;
        }
        $result[$key] = withoutComments($item);
    }
    return $result;
}

/**
 * Starts OJS for the journal in settings.json, as if a request had come to the journal's own address:
 * OJS's validation and plugins expect a journal in the request. Acts as the site administrator.
 */
function start(): Journal
{
    $urlPath = settings()['journal']['urlPath'] ?? fail('settings.json has no journal.urlPath.');
    $_SERVER['PATH_INFO'] = '/' . $urlPath;
    new CommandLineTool(['jps']);
    try {
        $journal = Application::get()->getRequest()->getContext();
    } catch (NotFoundHttpException) {
        $journal = null;
    }
    if (!$journal instanceof Journal) {
        fail("There is no journal \"{$urlPath}\". Run ./ojs install first.");
    }
    return $journal;
}

/** The journal's user group with this English abbreviation, e.g. "JE" for Journal editor. */
function userGroup(Journal $journal, string $abbrev): UserGroup
{
    foreach (UserGroup::withContextIds([$journal->getId()])->get() as $group) {
        if (($group->abbrev['en'] ?? null) === $abbrev) {
            return $group;
        }
    }
    fail("The journal has no user group \"{$abbrev}\".");
}

/**
 * Creates the user, or updates the name and password of an existing one, and gives them the roles.
 *
 * @param string[] $roles English abbreviations of the journal's user groups
 */
function ensureUser(
    Journal $journal,
    string $username,
    string $password,
    string $email,
    string $givenName,
    string $familyName,
    array $roles,
): User {
    $user = Repo::user()->getByUsername($username, true);
    $isNew = $user === null;
    if ($isNew) {
        if (Repo::user()->getByEmail($email, true)) {
            fail("Another account already uses {$email}.");
        }
        $user = Repo::user()->newDataObject();
        $user->setUsername($username);
        $user->setDateRegistered(Core::getCurrentDate());
        $user->setInlineHelp(1);
    }
    $user->setEmail($email);
    $user->setGivenName($givenName, 'en');
    $user->setFamilyName($familyName, 'en');
    $user->setCountry('KZ');
    $user->setAffiliation('Test account', 'en');
    $user->setPassword(Validation::encryptCredentials($username, $password));
    $user->setMustChangePassword(false);
    $user->setDisabled(false);
    $isNew ? Repo::user()->add($user) : Repo::user()->edit($user);
    $user = Repo::user()->getByUsername($username, true);

    foreach ($roles as $abbrev) {
        $group = userGroup($journal, $abbrev);
        if (!Repo::userGroup()->userInGroup($user->getId(), $group->id)) {
            Repo::userGroup()->assignUserToGroup($user->getId(), $group->id);
        }
    }
    return $user;
}

/** A random password that OJS's password rules accept. */
function newPassword(): string
{
    return 'Jps-' . bin2hex(random_bytes(12));
}
