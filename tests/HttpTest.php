<?php

declare(strict_types=1);

namespace SenLtd\ICalApi\Tests;

use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;

final class HttpTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        putenv('ICAL_API_TEST=1');
        require_once __DIR__ . '/../public/index.php';
    }

    private function app(): \Slim\App
    {
        return ical_api_app();
    }

    private function request(string $method, string $path, ?string $body = null, string $contentType = 'application/json'): array
    {
        $req = (new ServerRequestFactory())->createServerRequest($method, 'http://localhost' . $path);
        if ($body !== null) {
            $stream = (new StreamFactory())->createStream($body);
            $req    = $req->withBody($stream)->withHeader('Content-Type', $contentType);
            if ($contentType === 'application/json') {
                $parsed = json_decode($body, true);
                if (is_array($parsed)) {
                    $req = $req->withParsedBody($parsed);
                }
            }
        }
        $res  = $this->app()->handle($req);
        return [
            'status' => $res->getStatusCode(),
            'ct'     => $res->getHeaderLine('Content-Type'),
            'body'   => (string) $res->getBody(),
        ];
    }

    public function testHealthOk(): void
    {
        $r = $this->request('GET', '/health');
        $this->assertSame(200, $r['status']);
        $this->assertStringStartsWith('application/json', $r['ct']);
        $data = json_decode($r['body'], true);
        $this->assertSame('ok', $data['status']);
    }

    public function testHomepageServesHtml(): void
    {
        $r = $this->request('GET', '/');
        $this->assertSame(200, $r['status']);
        $this->assertStringStartsWith('text/html', $r['ct']);
        $this->assertStringContainsString('ical-api', $r['body']);
    }

    public function testPostIcalReturnsTextCalendar(): void
    {
        $body = json_encode([
            'calendar' => ['name' => 'Team'],
            'events'   => [[
                'title' => 'Standup',
                'start' => '2026-04-20T09:00:00Z',
                'end'   => '2026-04-20T09:15:00Z',
                'location' => 'HQ',
            ]],
        ]);
        $r = $this->request('POST', '/ical', $body);
        $this->assertSame(200, $r['status']);
        $this->assertStringStartsWith('text/calendar', $r['ct']);
        $this->assertStringContainsString('BEGIN:VCALENDAR', $r['body']);
        $this->assertStringContainsString('SUMMARY:Standup', $r['body']);
        $this->assertStringContainsString('LOCATION:HQ', $r['body']);
    }

    public function testPostIcalEmitsCrlf(): void
    {
        $body = json_encode([
            'calendar' => ['name' => 'x'],
            'events'   => [[
                'title' => 't',
                'start' => '2026-04-20T09:00:00Z',
                'end'   => '2026-04-20T10:00:00Z',
            ]],
        ]);
        $r = $this->request('POST', '/ical', $body);
        $this->assertStringContainsString("\r\n", $r['body']);
        $this->assertSame(substr_count($r['body'], "\n"), substr_count($r['body'], "\r\n"));
    }

    public function testPostIcalEndBeforeStartReturns422(): void
    {
        $body = json_encode([
            'calendar' => ['name' => 'x'],
            'events'   => [[
                'title' => 'bad',
                'start' => '2026-04-20T10:00:00Z',
                'end'   => '2026-04-20T09:00:00Z',
            ]],
        ]);
        $r = $this->request('POST', '/ical', $body);
        $this->assertSame(422, $r['status']);
        $data = json_decode($r['body'], true);
        $this->assertSame('validation', $data['error']);
    }

    public function testValidateReturnsJsonErrors(): void
    {
        $r = $this->request('POST', '/validate', 'BEGIN:VCALENDAR', 'text/plain');
        $this->assertSame(200, $r['status']);
        $this->assertStringStartsWith('application/json', $r['ct']);
        $data = json_decode($r['body'], true);
        $this->assertFalse($data['valid']);
        $this->assertNotEmpty($data['errors']);
    }

    public function testValidateOnValidIcsReturnsValidTrue(): void
    {
        $good = file_get_contents(__DIR__ . '/fixtures/simple.ics');
        $r    = $this->request('POST', '/validate', (string) $good, 'text/plain');
        $this->assertSame(200, $r['status']);
        $data = json_decode($r['body'], true);
        $this->assertTrue($data['valid'], 'simple.ics should validate: ' . json_encode($data['errors']));
    }

    public function testGetIcalWithoutUrlReturns400(): void
    {
        $r = $this->request('GET', '/ical');
        $this->assertSame(400, $r['status']);
    }

    public function testGetIcalRejectsNonHttpUrl(): void
    {
        $r = $this->request('GET', '/ical?url=file:///etc/passwd');
        $this->assertSame(400, $r['status']);
        $data = json_decode($r['body'], true);
        $this->assertSame('bad_url', $data['error']);
    }

    public function testPostIcalBadJsonReturns4xx(): void
    {
        $r = $this->request('POST', '/ical', 'not json');
        $this->assertGreaterThanOrEqual(400, $r['status']);
        $this->assertLessThan(500, $r['status']);
    }

    public function testOversizedBodyReturns413(): void
    {
        putenv('ICAL_MAX_BODY=128');
        $body = str_repeat('a', 500);
        $r    = $this->request('POST', '/ical', $body);
        $this->assertSame(413, $r['status']);
        putenv('ICAL_MAX_BODY');
    }
}
