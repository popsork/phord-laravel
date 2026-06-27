<?php

namespace Phord\Laravel\Octane;

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Laravel\Octane\Contracts\Client;
use Laravel\Octane\OctaneResponse;
use Laravel\Octane\RequestContext;
use Phord\Worker\Connection;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Octane client/driver for Phord's worker transport.
 *
 * Octane is server-agnostic: a Client marshals the transport's request into an
 * Illuminate request and writes the response back over the transport. The actual
 * wire (two length-prefixed frames per message) lives in the framework-agnostic
 * Phord\Worker\Connection; this class is the Laravel-specific adaptation —
 * building the Illuminate request and extracting the Symfony response.
 *
 * Unlike the RoadRunner driver we do NOT go through PSR-7 (no nyholm/psr7
 * dependency): we build the Illuminate request straight from the JSON header +
 * raw body frame, and read the Symfony response straight back.
 */
class PhordClient implements Client
{
    public function __construct(private Connection $connection) {}

    /**
     * Marshal the request (JSON header in $context->data, raw body injected as
     * $context->data['body']) into an Illuminate request.
     */
    public function marshalRequest(RequestContext $context): array
    {
        $data = $context->data;

        $method = $data['method'] ?? 'GET';
        $uri = $data['uri'] ?? '/';
        $headers = $data['headers'] ?? [];
        $body = $data['body'] ?? '';

        // Expose incoming headers as $_SERVER HTTP_* vars so the framework
        // (host detection, content negotiation, etc.) sees them.
        $server = [];
        $contentType = '';
        foreach ($headers as $name => $value) {
            $value = is_array($value) ? implode(', ', $value) : $value;
            $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;

            if (strtolower($name) === 'content-type') {
                $server['CONTENT_TYPE'] = $value;
                $contentType = $value;
            } elseif (strtolower($name) === 'content-length') {
                $server['CONTENT_LENGTH'] = $value;
            }
        }

        // Symfony's Request::create does NOT parse a body passed as raw content
        // into the request bag. Parse the two body formats ourselves:
        //   * x-www-form-urlencoded -> $parameters (request bag for form posts)
        //   * multipart/form-data   -> fields + uploaded files
        // JSON is read by Laravel straight from the raw content, so leave as-is.
        $parameters = [];
        $files = [];
        $multipartFields = [];

        if ($body !== '' && stripos($contentType, 'application/x-www-form-urlencoded') !== false) {
            parse_str($body, $parameters);
        } elseif ($body !== '' && stripos($contentType, 'multipart/form-data') !== false) {
            if ($boundary = MultipartParser::boundary($contentType)) {
                [$multipartFields, $files] = MultipartParser::parse($body, $boundary);
            }
        }

        // Cookies must be passed as the $cookies bag — Symfony does NOT derive
        // them from HTTP_COOKIE. Without this, every request gets a fresh session
        // (sessions/auth break entirely).
        $cookies = $this->parseCookies($headers['cookie'] ?? '');

        $request = Request::create($uri, $method, $parameters, $cookies, $files, $server, $body);

        // For multipart, Symfony routes $parameters to the query bag, so push the
        // parsed fields explicitly into the request (POST) bag.
        if (! empty($multipartFields)) {
            $request->request->add($multipartFields);
        }

        return [$request, $context];
    }

    /**
     * Parse a "Cookie:" header value ("a=b; c=d") into a name => value map,
     * URL-decoding values to mirror PHP's $_COOKIE.
     */
    private function parseCookies(string|array $header): array
    {
        $header = is_array($header) ? implode('; ', $header) : $header;
        $cookies = [];

        foreach (explode(';', $header) as $pair) {
            $pair = trim($pair);
            if ($pair === '') {
                continue;
            }

            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $cookies[trim($name)] = urldecode($value);
        }

        return $cookies;
    }

    /**
     * Send the response back to Elixir as a header frame + a raw body frame.
     */
    public function respond(RequestContext $context, OctaneResponse $octaneResponse): void
    {
        $response = $octaneResponse->response;

        if ($response instanceof StreamedResponse || $response instanceof BinaryFileResponse) {
            // For file downloads and streamed responses, getContent() is empty —
            // the body is produced by sendContent(). Buffer it into one frame.
            // This supports FINITE downloads/streams; open-ended streaming (SSE,
            // response()->eventStream) is NOT supported by the one-request /
            // one-response framing model and would block here. (Documented limit.)
            ob_start();
            $response->sendContent();
            $content = ob_get_clean() ?: '';
        } else {
            $content = $response->getContent();

            // Prepend any buffered output the app echoed during the request.
            if (! empty($octaneResponse->outputBuffer)) {
                $content = $octaneResponse->outputBuffer . $content;
            }
        }

        $this->connection->writeResponse($response->getStatusCode(), $response->headers->all(), $content);
    }

    /**
     * Report an unhandled error as a 500 response.
     */
    public function error(Throwable $e, Application $app, Request $request, RequestContext $context): void
    {
        $this->connection->writeResponse(500, ['content-type' => ['text/plain']], 'Internal Server Error: ' . $e->getMessage());
    }
}
