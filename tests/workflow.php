<?php

/**
 * Runs one article through the journal's whole workflow, the way people do it on the site: the author
 * submits, the editor sends it to review and accepts it with a request for the publication fee, OJS refuses
 * to publish it until the fee is paid, and then publishes it with a PDF and a DOI. The published article must
 * carry what Google Scholar and other indexes read, and its Crossref deposit must be valid by Crossref's own
 * schema.
 *
 * Every step of the author and the editor goes through OJS's web API with their own sign-in. Only what has
 * no API (test accounts, an issue) is set up through OJS's own classes.
 *
 * The fee is paid through the journal's card payment plugin (Halyk ePay). By default the bank is a stand-in
 * that gives each answer the real bank can give, so the test needs no network and checks that only a payment
 * the bank confirms for this order, amount, currency and terminal counts. With JPS_CARD_PAYMENT=1 the
 * author pays on the bank's real test page instead (./ojs test-card, which drives a browser): the fee is
 * then charged in tenge, the only currency the bank's test terminal takes.
 *
 * DOIs are made with Crossref's test prefix 10.5555 for the duration of the test, whatever the journal's own
 * prefix, and nothing is sent to Crossref. OJS checks the deposit against Crossref's schema, which it downloads
 * from crossref.org; without that network access the check is skipped, unless JPS_CROSSREF_SCHEMA=required.
 *
 * The test removes everything it made at the end.
 *
 * Usage, from the project folder: ./ojs test   (or: docker compose exec -T ojs php < tests/workflow.php)
 */

declare(strict_types=1);

require '/usr/local/lib/jps/jps.php';

use APP\core\Application;
use APP\facades\Repo;
use APP\issue\Issue;
use APP\plugins\paymethod\halykEpay\HalykEpayBank;
use APP\plugins\paymethod\halykEpay\HalykEpayPlugin;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PKP\context\Context;
use PKP\core\Core;
use PKP\db\DAORegistry;
use PKP\decision\Decision;
use PKP\notification\Notification;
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
        // Requests go to the site's public address, connected to Apache in this container. A site on
        // HTTPS (behind Caddy on the server) is reached on Apache's own HTTPS port, whose certificate is
        // made up by PKP's image: OJS then sees HTTPS, and sends its secure-only cookies.
        $https = str_starts_with((string) getenv('OJS_BASE_URL'), 'https:');
        $port = $https ? 443 : 80;
        $hostAndPort = str_contains($host, ':') ? $host : "{$host}:{$port}";
        $this->http = new Client([
            'base_uri' => ($https ? 'https' : 'http') . "://{$host}",
            'curl' => [CURLOPT_CONNECT_TO => ["{$hostAndPort}:127.0.0.1:{$port}"]],
            'verify' => !$https,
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

    /** POSTs a form on the site; returns [status, Location header, body]. */
    public function post(string $path, array $form): array
    {
        $response = $this->http->post($path, ['form_params' => $form]);
        return [$response->getStatusCode(), $response->getHeaderLine('Location'), (string) $response->getBody()];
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

/** The bank, answering status checks with whatever the test sets. */
final class StandInBank extends HalykEpayBank
{
    /** @var array<string, array> invoiceId => the bank's reply */
    public array $statuses = [];

    public function __construct()
    {
        parent::__construct(true, 'stand-in', 'stand-in-secret', 'stand-in-terminal', new Client());
    }

    public function paymentToken(string $invoiceId, string $amount, string $currency, string $secretHash, string $postLink): array
    {
        throw new RuntimeException('The stand-in bank does not open payment pages.');
    }

    public function transactionStatus(string $invoiceId): array
    {
        return $this->statuses[$invoiceId] ?? ['resultCode' => '102', 'resultMessage' => 'invoice not found', 'transaction' => null];
    }

    /** The bank's reply for a payment charged with these details. */
    public static function charged(string $invoiceId, float $amount, string $currency, string $terminal, array $data): array
    {
        return ['resultCode' => '100', 'resultMessage' => 'SUCCESS', 'transaction' => [
            'id' => 'stand-in-' . $invoiceId, 'invoiceID' => $invoiceId, 'amount' => $amount, 'currency' => $currency,
            'terminalID' => $terminal, 'statusName' => 'CHARGE', 'reasonCode' => '0', 'reference' => '000000000000',
            'data' => json_encode($data),
        ]];
    }
}

/** The content of the <meta name="$name"> tags on a page. */
function metaTags(string $html, string $name): array
{
    preg_match_all('/<meta name="' . preg_quote($name, '/') . '" content="([^"]*)"/', $html, $m);
    return array_map(fn ($value) => html_entity_decode($value, ENT_QUOTES | ENT_HTML5), $m[1]);
}

/** A one-page PDF, the article's full text. */
function articlePdf(string $title): string
{
    $text = 'BT /F1 14 Tf 24 70 Td (' . addcslashes($title, '()\\') . ') Tj ET';
    $objects = [
        '<< /Type /Catalog /Pages 2 0 R >>',
        '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 420 144] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
        '<< /Length ' . strlen($text) . " >>\nstream\n{$text}\nendstream",
        '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
    ];
    $pdf = "%PDF-1.4\n";
    $offsets = [];
    foreach ($objects as $i => $object) {
        $offsets[] = strlen($pdf);
        $pdf .= ($i + 1) . " 0 obj\n{$object}\nendobj\n";
    }
    $xref = strlen($pdf);
    $pdf .= 'xref' . "\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
    foreach ($offsets as $offset) {
        $pdf .= sprintf("%010d 00000 n \n", $offset);
    }
    return $pdf . 'trailer' . "\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
}

/** Waits for an e-mail to $to whose subject contains $subject, sent after $since. */
function mailArrived(string $to, string $subject, string $since): bool
{
    $mailpit = new Client(['base_uri' => 'http://mailpit:8025', 'http_errors' => false, 'timeout' => 10]);
    for ($i = 0; $i < 20; $i++) {
        $result = json_decode((string) $mailpit->get('/api/v1/search', ['query' => ['query' => "to:{$to}"]])->getBody(), true);
        foreach ($result['messages'] ?? [] as $message) {
            if ($message['Created'] >= $since && str_contains($message['Subject'], $subject)) {
                return true;
            }
        }
        // OJS sends some mail from its job queue, which the worker container runs within seconds.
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

// --- Setup: accounts, and the payment method -----------------------------------------------------
$byCard = getenv('JPS_CARD_PAYMENT') === '1';
$password = getenv('JPS_E2E_PASSWORD') ?: newPassword();
$author = ensureUser($journal, 'e2e-author', $password, 'e2e-author@test.example', 'Test', 'Author', ['AU']);
$editor = ensureUser($journal, 'e2e-editor', $password, 'e2e-editor@test.example', 'Test', 'Editor', ['JE']);

$plugin = PluginRegistry::loadCategory('paymethod')[HalykEpayPlugin::NAME] ?? null;

// Journal settings the test changes for its duration: DOIs with the test prefix, never deposited, and with
// ./ojs test-card the currency the bank's test terminal takes.
const TEST_DOI_PREFIX = '10.5555';
$testSettings = [
    Context::SETTING_ENABLE_DOIS => true,
    Context::SETTING_DOI_PREFIX => TEST_DOI_PREFIX,
    Context::SETTING_DOI_AUTOMATIC_DEPOSIT => false,
] + ($byCard ? ['currency' => 'KZT'] : []);
$saved = [];
foreach ($testSettings as $key => $value) {
    $saved[$key] = $journal->getData($key);
}
$journal = app()->get('context')->edit($journal, $testSettings, $request);

try {
    $fee = (float) $journal->getData('publicationFee');
    $test->require($journal->getData('paymentsEnabled') && $fee > 0, "the journal charges a publication fee ({$fee} {$journal->getData('currency')})");
    $test->require(
        $plugin !== null && $journal->getData('paymentPluginName') === HalykEpayPlugin::NAME && $plugin->isConfigured($journal),
        'authors pay it by card through Halyk ePay'
    );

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
    [, $publication] = $e->api('GET', "submissions/{$submissionId}/publications/{$publicationId}");
    $doi = $publication['doiObject']['doi'] ?? '';
    $test->check(str_starts_with($doi, TEST_DOI_PREFIX . '/'), "it gets a DOI ({$doi})", $publication['doiObject'] ?? null);

    echo "Author's mail\n";
    $test->check(mailArrived('e2e-author@test.example', 'Payment Request', $since), 'the author gets the payment request by e-mail');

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

    // The full text as a PDF galley. Galleys have no API; their file is uploaded like any other.
    $galleyId = Repo::galley()->add(Repo::galley()->newDataObject([
        'publicationId' => $publicationId, 'label' => 'PDF', 'locale' => 'en', 'seq' => 0,
    ]));
    [$status, $file] = $e->api('POST', "submissions/{$submissionId}/files", multipart: [
        ['name' => 'file', 'contents' => articlePdf($title), 'filename' => 'article.pdf'],
        ['name' => 'fileStage', 'contents' => (string) SubmissionFile::SUBMISSION_FILE_PROOF],
        ['name' => 'assocType', 'contents' => (string) Application::ASSOC_TYPE_REPRESENTATION],
        ['name' => 'assocId', 'contents' => (string) $galleyId],
        ['name' => 'genreId', 'contents' => (string) DAORegistry::getDAO('GenreDAO')->getByKey('SUBMISSION', $journal->getId())->getId()],
    ]);
    $test->require($status === 200, 'the editor uploads the PDF of the article', $file);
    Repo::galley()->edit(Repo::galley()->get($galleyId), ['submissionFileId' => $file['id']]);

    [$status, $body] = $e->api('PUT', "submissions/{$submissionId}/publications/{$publicationId}/publish");
    $test->check(
        $status === 400 && isset($body['publicationFeeStatus']),
        'OJS refuses to publish while the fee is unpaid',
        [$status, $body]
    );

    // --- 4. The author pays by card ----------------------------------------------------------------
    echo "Card payment\n";
    $notice = Notification::withType(Notification::NOTIFICATION_TYPE_PAYMENT_REQUIRED)
        ->withUserId($author->getId())->withContextId($journal->getId())->orderByDesc('notification_id')->first();
    $test->require($notice !== null, 'the author has a task to pay the fee');
    $queuedPaymentId = (int) $notice->assocId;
    $queuedPayment = DAORegistry::getDAO('QueuedPaymentDAO')->getById($queuedPaymentId);
    $amount = HalykEpayPlugin::amount($queuedPayment->getAmount());
    $currency = $queuedPayment->getCurrencyCode();

    [$status, $html] = $a->page("/index.php/{$path}/payment/pay/{$queuedPaymentId}");
    $test->check($status === 200 && str_contains($html, "Pay {$amount} {$currency} by card"), "the payment link shows a button to pay {$amount} {$currency} by card");
    $pluginPath = "/index.php/{$path}/payment/plugin/" . HalykEpayPlugin::NAME;
    [$status, $location] = $a->post("{$pluginPath}/start", ['queuedPaymentId' => $queuedPaymentId]);
    $test->check($status === 302 && str_contains($location, "/payment/pay/{$queuedPaymentId}"), 'the payment does not start without the form\'s token');
    [$status, $html] = (new Session($host, $path))->page("{$pluginPath}/return?queuedPaymentId={$queuedPaymentId}&invoiceId=bogus");
    $test->check($status === 200 && str_contains($html, 'could not be confirmed'), 'a made-up return from the bank does not count as payment');
    [$status] = (new Session($host, $path))->post("{$pluginPath}/notify?queuedPaymentId={$queuedPaymentId}&invoiceId=123456789012", ['secret_hash' => 'forged', 'invoiceId' => '123456789012']);
    $test->check($status === 400, 'a forged notice from the bank is refused');

    if ($byCard) {
        // ./ojs test-card reads this line, pays in a browser, and the test goes on once the fee is paid.
        echo 'PAY-BY-CARD ' . $request->url($path, 'payment', 'pay', [$queuedPaymentId]) . "\n";
        for ($i = 0; $i < 300 && DAORegistry::getDAO('QueuedPaymentDAO')->getById($queuedPaymentId); $i++) {
            sleep(1);
        }
        $test->require(DAORegistry::getDAO('QueuedPaymentDAO')->getById($queuedPaymentId) === null, 'the card payment on the bank\'s test page is recorded');
    } else {
        $bank = $plugin->bank = new StandInBank();
        $order = fn () => (string) random_int(100000000000, 999999999999);
        $ours = ['queuedPaymentId' => $queuedPaymentId, 'contextId' => $journal->getId()];
        $settle = fn (string $invoiceId) => $plugin->settle($request, $journal, $queuedPaymentId, $invoiceId)['result'];

        $test->check($settle($order()) === HalykEpayPlugin::PENDING, 'nothing is recorded while the bank has no payment');
        $declined = $order();
        $bank->statuses[$declined] = ['resultCode' => '101', 'resultMessage' => 'REJECT', 'transaction' => ['invoiceID' => $declined, 'statusName' => 'REJECT', 'reasonCode' => '3509']];
        $test->check($settle($declined) === HalykEpayPlugin::DECLINED, 'a declined card is reported as declined');
        foreach ([
            'another order' => [$fee, $currency, 'stand-in-terminal', ['queuedPaymentId' => $queuedPaymentId + 1000] + $ours],
            'a smaller amount' => [$fee - 1, $currency, 'stand-in-terminal', $ours],
            'another currency' => [$fee, $currency === 'KZT' ? 'USD' : 'KZT', 'stand-in-terminal', $ours],
            'another terminal' => [$fee, $currency, 'someone-else', $ours],
        ] as $what => [$paid, $paidCurrency, $terminal, $data]) {
            $invoiceId = $order();
            $bank->statuses[$invoiceId] = StandInBank::charged($invoiceId, (float) $paid, $paidCurrency, $terminal, $data);
            $test->check($settle($invoiceId) === HalykEpayPlugin::INVALID, "a payment for {$what} does not count");
        }
        $test->check(DAORegistry::getDAO('QueuedPaymentDAO')->getById($queuedPaymentId) !== null, 'so the fee is still due');

        $invoiceId = $order();
        $bank->statuses[$invoiceId] = StandInBank::charged($invoiceId, $fee, $currency, 'stand-in-terminal', $ours);
        $test->check($settle($invoiceId) === HalykEpayPlugin::PAID, 'the payment the bank confirms is recorded');
        $test->check($settle($invoiceId) === HalykEpayPlugin::ALREADY_PAID, 'and recorded only once when the bank reports it again');
    }

    $completed = DAORegistry::getDAO('OJSCompletedPaymentDAO')->getByAssoc(null, \APP\payment\ojs\OJSPaymentManager::PAYMENT_TYPE_PUBLICATION, $submissionId);
    $test->check($completed && $completed->getPayMethodPluginName() === HalykEpayPlugin::NAME, 'OJS shows the fee as paid by card');
    $test->check(
        !Notification::withAssoc(Application::ASSOC_TYPE_QUEUED_PAYMENT, $queuedPaymentId)->withType(Notification::NOTIFICATION_TYPE_PAYMENT_REQUIRED)->exists(),
        'the author no longer has a task to pay'
    );
    $logged = Repo::eventLog()->getCollector()->filterByAssoc(Application::ASSOC_TYPE_SUBMISSION, [$submissionId])->getMany()
        ->contains(fn ($entry) => str_contains((string) $entry->getData('message'), 'paid by card through Halyk ePay'));
    $test->check($logged, "the bank's reference is in the submission's activity log");
    [$status, $grid] = $e->page("/index.php/{$path}/\$\$\$call\$\$\$/grid/event-log/submission-event-log-grid/fetch-grid?submissionId={$submissionId}");
    $test->check($status === 200 && str_contains($grid, 'paid by card through Halyk ePay'), 'the editor sees it in the activity log', [$status, substr($grid, 0, 300)]);

    [$status, $body] = $e->api('PUT', "submissions/{$submissionId}/publications/{$publicationId}/publish");
    $test->require($status === 200 && ($body['status'] ?? null) === PKPSubmission::STATUS_PUBLISHED, 'then OJS publishes it', [$status, $body]);

    $visitor = new Session($host, $path);
    [$status, $html] = $visitor->page("/index.php/{$path}/article/view/{$submissionId}");
    $test->check($status === 200 && str_contains($html, $title), 'a visitor can read the article');
    $test->check(str_contains($html, "https://doi.org/{$doi}"), 'the article page shows its DOI as a link');

    // --- 6. What indexes read ------------------------------------------------------------------------
    echo "Indexing\n";
    $test->check(metaTags($html, 'citation_title') === [$title], 'Google Scholar tags: title');
    $test->check(metaTags($html, 'citation_author') === ['Test Author'], 'Google Scholar tags: author', metaTags($html, 'citation_author'));
    $test->check(metaTags($html, 'citation_journal_title') === [$journal->getLocalizedName()], 'Google Scholar tags: journal');
    $test->check(metaTags($html, 'citation_doi') === [$doi], 'Google Scholar tags: DOI');
    $test->check(count(metaTags($html, 'citation_date')) === 1, 'Google Scholar tags: date');
    $pdfUrls = metaTags($html, 'citation_pdf_url');
    $test->check(count($pdfUrls) === 1, 'Google Scholar tags: link to the PDF');
    if ($pdfUrls) {
        $url = parse_url($pdfUrls[0]);
        [$status, $pdf] = $visitor->page(($url['path'] ?? '') . (isset($url['query']) ? "?{$url['query']}" : ''));
        $test->check($status === 200 && str_starts_with($pdf, '%PDF-'), 'the PDF link gives the PDF', [$status, substr($pdf, 0, 60)]);
    }
    $test->check(metaTags($html, 'DC.Title') === [$title] && metaTags($html, 'DC.Identifier.DOI') === [$doi], 'Dublin Core tags: title and DOI');

    // --- 7. The Crossref deposit -----------------------------------------------------------------------
    echo "Crossref\n";
    PluginRegistry::loadPlugin('generic', 'crossref', $journal->getId());
    $crossref = PluginRegistry::getPlugin('importexport', 'CrossrefExportPlugin');
    $test->require($crossref !== null, "OJS's Crossref plugin is there");
    // OJS checks the deposit against the schema on crossref.org. Without access to it, the check is skipped
    // up front, rather than left to fail inside OJS with a page of warnings.
    $schemaUrl = 'https://www.crossref.org/schemas/crossref5.4.0.xsd';
    $required = getenv('JPS_CROSSREF_SCHEMA') === 'required';
    $reachable = $required || @file_get_contents($schemaUrl, false, stream_context_create(['http' => ['timeout' => 15]]), 0, 100) !== false;
    $schemaErrors = [];
    $deposit = $crossref->exportXML([Repo::submission()->get($submissionId)], 'article=>crossref-xml', $journal, !$reachable, $schemaErrors);
    if ($file = getenv('JPS_CROSSREF_XML')) {
        file_put_contents($file, $deposit);
    }
    $test->check(str_contains($deposit, "<doi>{$doi}</doi>"), 'the deposit has the DOI');
    $test->check(str_contains($deposit, '<resource>' . htmlspecialchars($request->url($path, 'article', 'view', [$submissionId]), ENT_XML1) . '</resource>'), 'the DOI leads to the article page');
    $test->check(str_contains($deposit, htmlspecialchars($title, ENT_XML1)), 'the deposit has the title');
    $test->check(str_contains($deposit, 'application/pdf'), 'the deposit links the PDF (for Similarity Check and text mining)');
    if ($reachable) {
        $messages = array_map(fn ($error) => trim($error->message), $schemaErrors);
        $test->check(!$messages, "the deposit is valid by Crossref's schema (5.4.0)", array_slice($messages, 0, 5));
    } else {
        echo "  skip  the deposit is valid by Crossref's schema: no access to crossref.org from here (CI checks it)\n";
    }
} catch (Throwable $error) {
    echo "  {$error->getMessage()}\n";
    if (!$error instanceof RuntimeException) {
        echo $error->getTraceAsString(), "\n";
    }
    $test->check(false, 'the test ran to the end');
} finally {
    // --- Cleanup: nothing of the test stays in the journal -----------------------------------------
    // ...unless JPS_KEEP_ARTICLE=1: the backup tests then check that the published article survives a restore.
    $keep = getenv('JPS_KEEP_ARTICLE') === '1' && !$test->failures();
    if ($keep) {
        echo "Kept the published article for the backup tests: submission {$created['submission']}\n";
    }
    if (!$keep && $created['submission'] && ($submission = Repo::submission()->get($created['submission']))) {
        Repo::submission()->delete($submission);
    }
    if (!$keep && $created['issue'] && ($issue = Repo::issue()->get($created['issue']))) {
        Repo::issue()->delete($issue);
    }
    $journal = app()->get('context')->get($journal->getId());
    app()->get('context')->edit($journal, $saved, $request);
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
