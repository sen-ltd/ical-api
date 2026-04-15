<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use SenLtd\ICalApi\EventValidator;
use SenLtd\ICalApi\ICalBuilder;
use SenLtd\ICalApi\ICalValidator;
use SenLtd\ICalApi\Middleware\JsonRequestLogger;
use SenLtd\ICalApi\ValidationError;
use Slim\Factory\AppFactory;

require __DIR__ . '/../vendor/autoload.php';

function ical_api_app(): \Slim\App
{
    $app = AppFactory::create();
    $app->addBodyParsingMiddleware();
    $app->add(new JsonRequestLogger());
    $app->addRoutingMiddleware();
    $app->addErrorMiddleware(false, false, false);

    $version      = '1.0.0';
    $maxBodyBytes = (int) (getenv('ICAL_MAX_BODY') ?: 262144);   // 256 KB
    $maxFetchBytes = (int) (getenv('ICAL_MAX_FETCH') ?: 524288); // 512 KB

    $jsonResponse = static function (ResponseInterface $response, array $payload, int $status = 200): ResponseInterface {
        $response->getBody()->write(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return $response
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withStatus($status);
    };

    $icalResponse = static function (ResponseInterface $response, string $ics): ResponseInterface {
        $response->getBody()->write($ics);
        return $response
            ->withHeader('Content-Type', 'text/calendar; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store')
            ->withStatus(200);
    };

    $buildFromPayload = static function (ResponseInterface $response, mixed $body) use ($jsonResponse, $icalResponse): ResponseInterface {
        if (!is_array($body)) {
            return $jsonResponse($response, ['error' => 'bad_json', 'message' => 'request body must be JSON object'], 400);
        }
        try {
            $validated = EventValidator::validate($body);
        } catch (ValidationError $e) {
            return $jsonResponse($response, [
                'error'   => 'validation',
                'field'   => $e->field,
                'message' => $e->getMessage(),
            ], 422);
        }
        $ics = ICalBuilder::build($validated);
        return $icalResponse($response, $ics);
    };

    $app->get('/health', function (ServerRequestInterface $request, ResponseInterface $response) use ($jsonResponse, $version) {
        return $jsonResponse($response, [
            'status'  => 'ok',
            'version' => $version,
        ]);
    });

    $app->post('/ical', function (ServerRequestInterface $request, ResponseInterface $response) use ($buildFromPayload, $jsonResponse, $maxBodyBytes) {
        $body = (string) $request->getBody();
        if (strlen($body) > $maxBodyBytes) {
            return $jsonResponse($response, ['error' => 'too_large', 'limit' => $maxBodyBytes], 413);
        }
        $parsed = $request->getParsedBody();
        if ($parsed === null && $body !== '') {
            $parsed = json_decode($body, true);
        }
        return $buildFromPayload($response, $parsed);
    });

    $app->get('/ical', function (ServerRequestInterface $request, ResponseInterface $response) use ($buildFromPayload, $jsonResponse, $maxFetchBytes) {
        $q   = $request->getQueryParams();
        $url = (string) ($q['url'] ?? '');
        if ($url === '') {
            return $jsonResponse($response, ['error' => 'missing_url', 'message' => 'GET /ical requires ?url='], 400);
        }
        if (!preg_match('#^https?://#', $url)) {
            return $jsonResponse($response, ['error' => 'bad_url', 'message' => 'only http/https URLs are allowed'], 400);
        }
        $fetched = ical_api_fetch($url, $maxFetchBytes);
        if ($fetched === null) {
            return $jsonResponse($response, ['error' => 'fetch_failed', 'message' => 'could not fetch url or size exceeded'], 502);
        }
        $decoded = json_decode($fetched, true);
        if (!is_array($decoded)) {
            return $jsonResponse($response, ['error' => 'bad_json', 'message' => 'fetched body is not a JSON object'], 400);
        }
        return $buildFromPayload($response, $decoded);
    });

    $app->post('/validate', function (ServerRequestInterface $request, ResponseInterface $response) use ($jsonResponse, $maxBodyBytes) {
        $body = (string) $request->getBody();
        if (strlen($body) > $maxBodyBytes) {
            return $jsonResponse($response, ['error' => 'too_large', 'limit' => $maxBodyBytes], 413);
        }
        $errors = ICalValidator::validate($body);
        return $jsonResponse($response, [
            'valid'  => $errors === [],
            'errors' => $errors,
        ]);
    });

    $app->get('/', function (ServerRequestInterface $request, ResponseInterface $response) {
        $response->getBody()->write(ical_api_home_page());
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    });

    return $app;
}

function ical_api_fetch(string $url, int $maxBytes): ?string
{
    $ctx = stream_context_create([
        'http' => [
            'method'        => 'GET',
            'timeout'       => 5,
            'follow_location' => 1,
            'max_redirects' => 3,
            'header'        => "User-Agent: ical-api/1.0\r\nAccept: application/json\r\n",
        ],
    ]);
    $fh = @fopen($url, 'rb', false, $ctx);
    if ($fh === false) {
        return null;
    }
    $buf   = '';
    $total = 0;
    while (!feof($fh)) {
        $chunk = fread($fh, 8192);
        if ($chunk === false) {
            fclose($fh);
            return null;
        }
        $total += strlen($chunk);
        if ($total > $maxBytes) {
            fclose($fh);
            return null;
        }
        $buf .= $chunk;
    }
    fclose($fh);
    return $buf;
}

function ical_api_home_page(): string
{
    return <<<'HTML'
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>ical-api — JSON events to RFC 5545 .ics</title>
<style>
  body { font-family: -apple-system, system-ui, sans-serif; margin: 0; background: #0b0b0f; color: #ddd; line-height: 1.55; }
  main { max-width: 820px; margin: 0 auto; padding: 40px 24px; }
  h1 { font-size: 26px; margin: 0 0 4px; }
  h2 { font-size: 18px; margin: 32px 0 8px; color: #9cf; }
  code, pre { font-family: ui-monospace, monospace; font-size: 13px; }
  pre { background: #141420; color: #e6e6e6; padding: 14px 16px; border-radius: 6px; overflow-x: auto; border: 1px solid #222; }
  a { color: #6cf; }
  .pill { display: inline-block; padding: 2px 8px; border-radius: 10px; background: #223; color: #9cf; font-size: 11px; text-transform: uppercase; letter-spacing: 0.5px; }
  small { color: #888; }
</style>
</head>
<body>
<main>
  <span class="pill">RFC 5545</span>
  <h1>ical-api</h1>
  <small>A tiny PHP HTTP service that generates iCalendar (.ics) feeds from JSON event data &middot; <a href="https://github.com/sen-ltd/ical-api">GitHub</a></small>

  <h2>POST /ical</h2>
  <pre>curl -sS -X POST http://localhost:8000/ical \
  -H "Content-Type: application/json" \
  -d '{
    "calendar": {"name": "Team", "timezone": "UTC"},
    "events": [
      {
        "title": "Standup",
        "start": "2026-04-20T09:00:00Z",
        "end":   "2026-04-20T09:15:00Z",
        "location": "Meet room",
        "recurrence": {"freq": "DAILY", "interval": 1, "count": 10}
      }
    ]
  }'</pre>

  <h2>Response</h2>
  <pre>BEGIN:VCALENDAR
VERSION:2.0
PRODID:-//SEN LLC//ical-api 1.0//EN
CALSCALE:GREGORIAN
METHOD:PUBLISH
X-WR-CALNAME:Team
BEGIN:VEVENT
UID:...@ical-api
DTSTAMP:20260415T120000Z
DTSTART:20260420T090000Z
DTEND:20260420T091500Z
SUMMARY:Standup
LOCATION:Meet room
RRULE:FREQ=DAILY;INTERVAL=1;COUNT=10
END:VEVENT
END:VCALENDAR</pre>

  <h2>POST /validate</h2>
  <p>Accept .ics text and return structural errors (missing VERSION, PRODID, UID, DTSTAMP, etc).</p>

  <h2>Other routes</h2>
  <ul>
    <li><code>GET /ical?url=&lt;json-source&gt;</code> — fetch JSON from URL, return .ics (512 KB cap)</li>
    <li><code>GET /health</code> — service health</li>
  </ul>
</main>
</body>
</html>
HTML;
}

if (!getenv('ICAL_API_TEST') && PHP_SAPI !== 'cli') {
    $app = ical_api_app();
    $app->run();
}
