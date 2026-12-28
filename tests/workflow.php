<?php

/**
 * Runs one article through the journal's whole workflow, the way people do it on the site: the author
 * submits, the editor sends it to review and accepts it with a request for the publication fee, OJS refuses
 * to publish it until the fee is paid, and then publishes it.
 *
 * Every step of the author and the editor goes through OJS's web API with their own sign-in. Only what has
 * no API (test accounts, an issue, the stand-in payment method) is set up through OJS's own classes.
 *
 * Until the card payment plugin exists (stage 4), OJS's built-in "manual payment" plugin stands in for it
 * during the test, so that OJS treats the fee as collectable. The test removes everything it made at the end.
 *
 * Usage, from the project folder: ./ojs test   (or: docker compose exec -T ojs php < tests/workflow.php)
 */

declare(strict_types=1);

require '/usr/local/lib/jps/jps.php';

use APP\core\Application;
use APP\facades\Repo;
use APP\issue\Issue;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PKP\core\Core;
use PKP\db\DAORegistry;
use PKP\decision\Decision;
use PKP\plugins\PluginRegistry;
use PKP\submission\PKPSubmission;
use PKP\submissionFile\SubmissionFile;

use function Jps\ensureUser;
use function Jps\newPassword;
use function Jps\start;

/** One person signed in to the site, with their own cookies. */
final class Session
{
    private Client $http;
    private string $csrfToken = '';

    public function __construct(private string $host, private string $journalPath)
    {
        // Requests go to the site's public address, connected to Apache in this container.
        $hostAndPort = str_contains($host, ':') ? $host : "{$host}:80";
        $this->http = new Client([
            'base_uri' => "http://{$host}",
            'curl' => [CURLOPT_CONNECT_TO => ["{$hostAndPort}:127.0.0.1:80"]],
            'cookies' => new CookieJar(),
            'http_errors' => false,
            'allow_redirects' => false,
            'timeout' => 300,
        ]);
    }

    /** GETs a page, following OJS's redirects inside the container; returns [status, body]. */
    public function page(string $path): array
    {
        for ($i = 0; $i < 5; $i++) {
            $response = $this->http->get($path);
            $location = $response->getHeaderLine('Location');
            if ($response->getStatusCode() < 300 || $response->getStatusCode() >= 400 || $location === '') {
                return [$response->getStatusCode(), (string) $response->getBody()];
            }
            $url = parse_url($location);
            $path = ($url['path'] ?? '/') . (isset($url['query']) ? '?' . $url['query'] : '');
        }
        throw new RuntimeException("Too many redirects at {$path}");
    }

    public function signIn(string $username, string $password): void
    {
        [, $html] = $this->page("/index.php/{$this->journalPath}/login");
        preg_match('/name="csrfToken" value="([^"]*)"/', $html, $m) || throw new RuntimeException('No sign-in form.');
        $response = $this->http->post("/index.php/{$this->journalPath}/login/signIn", ['form_params' => [
            'csrfToken' => $m[1],
            'username' => $username,
            'password' => $password,
        ]]);
        if ($response->getStatusCode() !== 302 || str_contains($response->getHeaderLine('Location'), '/login')) {
            throw new RuntimeException("{$username} could not sign in.");
        }
        // The session's token, which the API wants with every change.
        [, $html] = $this->page("/index.php/{$this->journalPath}");
        preg_match('/<meta name="csrf-token" content="([^"]*)"/', $html, $m) || throw new RuntimeException('No CSRF token.');
        $this->csrfToken = $m[1];
    }

    /** Calls the journal's API; returns [status, decoded JSON]. */
    public function api(string $method, string $endpoint, ?array $json = null, ?array $multipart = null): array
    {
        $options = ['headers' => ['X-Csrf-Token' => $this->csrfToken, 'Accept' => 'application/json']];
        if ($json !== null) {
            $options['json'] = $json;
        }
        if ($multipart !== null) {
            $options['multipart'] = $multipart;
        }
        $response = $this->http->request($method, "/index.php/{$this->journalPath}/api/v1/{$endpoint}", $options);
        $body = (string) $response->getBody();
        return [$response->getStatusCode(), json_decode($body, true) ?? $body];
    }
}

final class Test
{
    private int $failures = 0;

    public function check(bool $ok, string $what, mixed $details = null): bool
    {
        echo $ok ? "  ok    {$what}\n" : "  FAIL  {$what}\n";
        if (!$ok) {
            $this->failures++;
            if ($details !== null) {
                echo '        ' . (is_string($details) ? $details : json_encode($details)) . "\n";
            }
        }
        return $ok;
    }

    /** Like check(), but the rest of the test makes no sense without it. */
    public function require(bool $ok, string $what, mixed $details = null): void
    {
        if (!$this->check($ok, $what, $details)) {
            throw new RuntimeException("Stopped: {$what}");
        }
    }

    public function failures(): int
    {
        return $this->failures;
    }
}

/** Waits for an e-mail to $to whose subject contains $subject, sent after $since. */
function mailArrived(string $to, string $subject, string $since, Session $anyone): bool
{
    $mailpit = new Client(['base_uri' => 'http://mailpit:8025', 'http_errors' => false, 'timeout' => 10]);
    for ($i = 0; $i < 20; $i++) {
        $result = json_decode((string) $mailpit->get('/api/v1/search', ['query' => ['query' => "to:{$to}"]])->getBody(), true);
        foreach ($result['messages'] ?? [] as $message) {
            if ($message['Created'] >= $since && str_contains($message['Subject'], $subject)) {
                return true;
            }
        }
        // OJS sends some mail from its job queue, which runs after web requests.
        $anyone->page('/index.php/index');
        sleep(1);
    }
    return false;
}

$journal = start();
$request = Application::get()->getRequest();
$host = trim((string) shell_exec('jps-host'));
$path = $journal->getPath();
$test = new Test();
$since = gmdate('Y-m-d\TH:i:s');
$created = ['submission' => null, 'issue' => null];

echo "Workflow test on {$path}\n";

// --- Setup: accounts, and the stand-in payment method --------------------------------------------
$password = newPassword();
$author = ensureUser($journal, 'e2e-author', $password, 'e2e-author@test.example', 'Test', 'Author', ['AU']);
$editor = ensureUser($journal, 'e2e-editor', $password, 'e2e-editor@test.example', 'Test', 'Editor', ['JE']);

$manual = PluginRegistry::loadCategory('paymethod')['ManualPayment'];
$saved = [
    'paymentPluginName' => $journal->getData('paymentPluginName'),
    'manualInstructions' => $manual->getSetting($journal->getId(), 'manualInstructions'),
];
$manual->updateSetting($journal->getId(), 'manualInstructions', 'Workflow test only.');
$journal = app()->get('context')->edit($journal, ['paymentPluginName' => 'ManualPayment'], $request);

try {
    $fee = (float) $journal->getData('publicationFee');
    $test->require($journal->getData('paymentsEnabled') && $fee > 0, "the journal charges a publication fee ({$fee} {$journal->getData('currency')})");

    // --- 1. The author submits --------------------------------------------------------------------
    echo "Author\n";
    $a = new Session($host, $path);
    $a->signIn('e2e-author', $password);

    $section = Repo::section()->getCollector()->filterByContextIds([$journal->getId()])->filterByAbbrevs(['ART'])->getMany()->first();
    [$status, $submission] = $a->api('POST', 'submissions', ['sectionId' => $section->getId(), 'locale' => 'en']);
    $test->require($status === 200, 'starts a submission', $submission);
    $submissionId = $created['submission'] = $submission['id'];
    $publicationId = $submission['currentPublicationId'];

    $title = 'Workflow test article ' . bin2hex(random_bytes(3));
    [$status, $body] = $a->api('PUT', "submissions/{$submissionId}/publications/{$publicationId}", [
        'title' => ['en' => $title],
        'abstract' => ['en' => '<p>An article made by the workflow test.</p>'],
        'keywords' => ['en' => ['testing', 'workflow']],
    ]);
    $test->check($status === 200, 'enters the title, abstract and keywords', $body);

    [$status, $contributors] = $a->api('GET', "submissions/{$submissionId}/publications/{$publicationId}/contributors");
    if ($status === 200 && empty($contributors['items'] ?? $contributors)) {
        [$status, $body] = $a->api('POST', "submissions/{$submissionId}/publications/{$publicationId}/contributors", [
            'givenName' => ['en' => 'Test'],
            'familyName' => ['en' => 'Author'],
            'email' => 'e2e-author@test.example',
            'country' => 'KZ',
            'userGroupId' => Jps\userGroup($journal, 'AU')->id,
            'includeInBrowse' => true,
        ]);
        $test->check($status === 200, 'adds themself as an author', $body);
    }

    [$status, $body] = $a->api('POST', "submissions/{$submissionId}/files", multipart: [
        ['name' => 'file', 'contents' => "Manuscript text.\n", 'filename' => 'manuscript.txt'],
        ['name' => 'fileStage', 'contents' => (string) SubmissionFile::SUBMISSION_FILE_SUBMISSION],
        ['name' => 'genreId', 'contents' => (string) DAORegistry::getDAO('GenreDAO')->getByKey('SUBMISSION', $journal->getId())->getId()],
    ]);
    $test->require($status === 200, 'uploads the manuscript', $body);

    [$status, $body] = $a->api('PUT', "submissions/{$submissionId}/submit", ['confirmCopyright' => true]);
    $test->require($status === 200, 'submits it', $body);

    // --- 2. The editor sends it to review and accepts it, asking for the fee -----------------------
    echo "Editor\n";
    $e = new Session($host, $path);
    $e->signIn('e2e-editor', $password);

    [$status, $body] = $e->api('POST', "submissions/{$submissionId}/decisions", ['decision' => Decision::EXTERNAL_REVIEW]);
    $test->require($status === 200, 'sends it to peer review', $body);

    [, $submission] = $e->api('GET', "submissions/{$submissionId}");
    $reviewRoundId = end($submission['reviewRounds'])['id'] ?? null;
    $test->require($reviewRoundId !== null, 'a review round is open');

    [$status, $body] = $e->api('POST', "submissions/{$submissionId}/decisions", [
        'decision' => Decision::ACCEPT,
        'reviewRoundId' => $reviewRoundId,
        'actions' => [['id' => 'payment', 'requestPayment' => true]],
    ]);
    $test->require($status === 200, 'accepts it and requests the publication fee', $body);

    [, $submission] = $e->api('GET', "submissions/{$submissionId}");
    $test->check($submission['stageId'] === WORKFLOW_STAGE_ID_EDITING, 'the article moves to copyediting');

    echo "Author's mail\n";
    $test->check(mailArrived('e2e-author@test.example', 'Payment Request', $since, $a), 'the author gets the payment request by e-mail');

    // --- 3. Publishing waits for the fee -----------------------------------------------------------
    echo "Publishing\n";
    $issue = Repo::issue()->newDataObject([
        'journalId' => $journal->getId(),
        'title' => ['en' => 'Workflow test issue'],
        'volume' => 1,
        'number' => 'T',
        'year' => (int) date('Y'),
        'showVolume' => true,
        'showNumber' => true,
        'showYear' => true,
        'showTitle' => true,
        'published' => true,
        'datePublished' => Core::getCurrentDate(),
        'accessStatus' => Issue::ISSUE_ACCESS_OPEN,
    ]);
    $created['issue'] = Repo::issue()->add($issue);

    [$status, $body] = $e->api('PUT', "submissions/{$submissionId}/publications/{$publicationId}", ['issueId' => $created['issue']]);
    $test->require($status === 200, 'the editor places the article in an issue', $body);

    [$status, $body] = $e->api('PUT', "submissions/{$submissionId}/publications/{$publicationId}/publish");
    $test->check(
        $status === 400 && isset($body['publicationFeeStatus']),
        'OJS refuses to publish while the fee is unpaid',
        [$status, $body]
    );

    [$status, $body] = $e->api('PUT', "_submissions/{$submissionId}/payment", ['publicationFeeStatus' => 'paid']);
    $test->require($status === 200, 'the fee is recorded as paid', $body);

    [$status, $body] = $e->api('PUT', "submissions/{$submissionId}/publications/{$publicationId}/publish");
    $test->require($status === 200 && ($body['status'] ?? null) === PKPSubmission::STATUS_PUBLISHED, 'then OJS publishes it', [$status, $body]);

    [$status, $html] = (new Session($host, $path))->page("/index.php/{$path}/article/view/{$submissionId}");
    $test->check($status === 200 && str_contains($html, $title), 'a visitor can read the article');
} catch (Throwable $error) {
    echo "  {$error->getMessage()}\n";
    if (!$error instanceof RuntimeException) {
        echo $error->getTraceAsString(), "\n";
    }
    $test->check(false, 'the test ran to the end');
} finally {
    // --- Cleanup: nothing of the test stays in the journal -----------------------------------------
    if ($created['submission'] && ($submission = Repo::submission()->get($created['submission']))) {
        Repo::submission()->delete($submission);
    }
    if ($created['issue'] && ($issue = Repo::issue()->get($created['issue']))) {
        Repo::issue()->delete($issue);
    }
    $manual->updateSetting($journal->getId(), 'manualInstructions', $saved['manualInstructions']);
    $journal = app()->get('context')->get($journal->getId());
    app()->get('context')->edit($journal, ['paymentPluginName' => $saved['paymentPluginName']], $request);
    foreach ([$author, $editor] as $user) {
        $user = Repo::user()->get($user->getId(), true);
        $user->setDisabled(true);
        Repo::user()->edit($user);
    }
}

if ($test->failures()) {
    echo "{$test->failures()} check(s) failed.\n";
    exit(1);
}
echo "The workflow works.\n";
