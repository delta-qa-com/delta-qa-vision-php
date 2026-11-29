<?php

declare(strict_types=1);

namespace DeltaQa\Vision;

/** A size of the page, in CSS points. */
final class Size
{
    public function __construct(public readonly int $width, public readonly int $height)
    {
    }

    public function equals(self $other): bool
    {
        return $this->width === $other->width && $this->height === $other->height;
    }

    public function __toString(): string
    {
        return "{$this->width}x{$this->height}";
    }
}

/** @internal A document of the page: its address, its depth (0 for the top one), and the adapter's own handle of it. */
final class PageDocument
{
    /** @param list<int> $handle */
    public function __construct(public readonly string $url, public readonly int $depth, public readonly array $handle)
    {
    }
}

/** @internal A function the page evaluates: its parameters, then its body, which reads its arguments by them. */
final class PageFunction
{
    /** @param list<string> $params */
    public function __construct(public readonly array $params, public readonly string $body)
    {
    }
}

/** @internal A resource read: its address, its status, its type, its bytes and their SHA-256. */
final class ReadResource
{
    public function __construct(public readonly string $url, public readonly int $status, public readonly ?string $contentType,
                                public readonly string $data, public readonly string $sha256)
    {
    }
}

/** @internal An answer read for an address, before its type is decided. */
final class Answered
{
    public function __construct(public readonly string $url, public readonly string $finalUrl, public readonly int $status,
                                public readonly string $contentTypeHeader, public readonly string $data)
    {
    }
}

/** A check sent at one size. */
final class SentCheck
{
    /** @param list<string> $unreadableCanvases @param list<string> $unreachableResources */
    public function __construct(public readonly Size $size, public readonly int $step, public readonly array $unreadableCanvases,
                                public readonly array $unreachableResources)
    {
    }
}

/** The verdict of one launch. */
final class LaunchResult
{
    public function __construct(public readonly Size $size, public readonly string $launchId, public readonly string $result,
                                public readonly bool $isNew, public readonly string $comparisonUrl)
    {
    }
}

/**
 * The relay: the steps every Vision SDK plays, in the same order — those of src/core/ of the JavaScript SDK. The page is
 * taken by the capture script of Delta-QA, which the package carries as its build compiled it; the relay
 * evaluates its functions, sends the commands of Chromium's protocol they need, reads outside the page what the page
 * cannot read, and talks to the gate. It writes no rule of a page.
 *
 * @internal
 */
final class Relay
{
    private const API = 'DeltaQaCapture';
    public const MAX_ZONES = 100;
    private const UNTYPED_BYTES = 'application/octet-stream';
    private const ANIMATED_IMAGE_MESSAGE_TYPE = 'image/svg+xml';
    private const MAX_RESOURCE_BYTES = 31_457_280;
    private const MAX_RESOURCES = 10_000;
    private const COPIED = ['Image', 'Font'];
    private const NO_COPY = ['Content unavailable', 'No resource with given URL found'];
    private const REDIRECTIONS = [301, 302, 303, 307, 308];
    private const MAX_REDIRECTIONS = 20;
    private const OUTSIDE_TIMEOUT_S = 30;
    /** The group of the page's protocol that holds the WebGL contexts listed, released once the page is taken. */
    private const HELD_CONTEXTS = 'delta-qa-vision-held-contexts';

    /** cURL's failures that say the address was not reached: refused, unresolved, timed out, TLS. */
    private const UNREACHED = [CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_CONNECT, CURLE_OPERATION_TIMEDOUT, CURLE_SSL_CONNECT_ERROR,
                               CURLE_SSL_CACERT, CURLE_RECV_ERROR, CURLE_SEND_ERROR, CURLE_GOT_NOTHING];

    private static ?string $script = null;

    /** The capture script, read from the package at the first call. */
    public static function captureScript(): string
    {
        if (self::$script === null) {
            $path = __DIR__ . '/delta-qa-capture.js';
            if (!is_file($path)) {
                throw new \LogicException('The capture script is not in the package: run scripts/copy_capture.php');
            }
            $read = (string) file_get_contents($path);
            if (!str_contains($read, self::API)) {
                throw new \LogicException('delta-qa-capture.js is not the capture script: it declares no DeltaQaCapture');
            }
            self::$script = $read;
        }
        return self::$script;
    }

    public static function capture(string $name): PageFunction
    {
        return new PageFunction(['args'], self::captureScript() . "\nreturn " . self::API . ".$name.apply(null, args);");
    }

    public static function captureOn(string $name): PageFunction
    {
        return new PageFunction(['element', 'args'], self::captureScript() . "\nreturn " . self::API . ".$name.apply(null, [element].concat(args));");
    }

    private static function lostDrawingsDeclaration(): string
    {
        return "function (...contexts) {\n" . self::captureScript() . "\nreturn " . self::API . ".lostDrawings(contexts);\n}";
    }

    // --- The page ------------------------------------------------------------------------------------------------

    /** @param list<PageDocument> $documents */
    public static function topOf(array $documents): PageDocument
    {
        if ($documents === [] || $documents[0]->depth !== 0) {
            throw new \LogicException('The adapter listed no top document first: the page has none to take');
        }
        return $documents[0];
    }

    /** @return array{url: string, title: string, html: string, engineStyles: string, unreadableCanvases: list<string>} */
    public static function takeSnapshot(SeleniumPageDriver $driver): array
    {
        $session = $driver->openCdp();
        try {
            return self::take($driver, $session, self::heldContexts($session));
        } finally {
            // The contexts listed stay held by the page's protocol until their group is released.
            $session->send('Runtime.releaseObjectGroup', ['objectGroup' => self::HELD_CONTEXTS]);
        }
    }

    /** @param list<string> $contexts @return array{url: string, title: string, html: string, engineStyles: string, unreadableCanvases: list<string>} */
    private static function take(SeleniumPageDriver $driver, CdpSession $session, array $contexts): array
    {
        // The notes are erased from every document on every path — those of a pass that failed halfway included.
        try {
            $refused = [];
            foreach (self::inEveryDocument($driver, 'note') as $result) {
                array_push($refused, ...($result ?? []));
            }
            $documents = $driver->documents();
            $top = self::topOf($documents);
            $unreadable = array_merge($refused, self::lostDrawings($session, $contexts));
            $read = [];
            $marked = [];
            try {
                self::readFrames($driver, $documents, $read, $marked);
                $url = $driver->url();
                $title = $driver->title();
                $html = $driver->evaluate($top, self::capture('serialize'), [$read]);
            } finally {
                self::unmark($driver, $marked);
            }
            $engineStyles = $driver->evaluate($top, self::capture('engineStyles'), []);
            $snapshot = ['url' => $url, 'title' => $title, 'html' => $html, 'engineStyles' => $engineStyles, 'unreadableCanvases' => $unreadable];
        } catch (\Throwable $failure) {
            self::eraseNotesAfter($driver, $failure);
            throw $failure;
        }
        self::inEveryDocument($driver, 'eraseNotes');
        return $snapshot;
    }

    /** Erases the notes once the take failed: the failure of the take stays the one thrown, the erase's is logged. */
    private static function eraseNotesAfter(SeleniumPageDriver $driver, \Throwable $failure): void
    {
        try {
            self::inEveryDocument($driver, 'eraseNotes');
        } catch (\Throwable $erase) { // logged beside the failure thrown, never dropped
            error_log(sprintf('Delta-QA Vision: erasing the notes of the page also failed, after %s: %s: %s', $failure::class, $erase::class, $erase->getMessage()));
        }
    }

    /** Takes the mark off every frame marked, even when one refuses: the first failure is thrown. @param list<mixed> $marked */
    private static function unmark(SeleniumPageDriver $driver, array $marked): void
    {
        $failure = null;
        foreach ($marked as $element) {
            try {
                $driver->evaluateOn($element, self::captureOn('unmarkFrame'), []);
            } catch (\Throwable $e) { // every frame is unmarked before the first failure is thrown
                $failure ??= $e;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /** @return list<string> */
    private static function heldContexts(CdpSession $session): array
    {
        $canvas = $session->send('Runtime.evaluate', ['expression' => "document.querySelector('canvas') !== null", 'returnByValue' => true])['result'];
        if (($canvas['value'] ?? null) !== true) {
            return [];
        }
        $lists = [];
        foreach (['WebGLRenderingContext', 'WebGL2RenderingContext'] as $kind) {
            $prototype = $session->send('Runtime.evaluate', ['expression' => "globalThis.$kind?.prototype", 'objectGroup' => self::HELD_CONTEXTS])['result']['objectId'] ?? null;
            if ($prototype !== null) {
                $lists[] = $session->send('Runtime.queryObjects', ['prototypeObjectId' => $prototype, 'objectGroup' => self::HELD_CONTEXTS])['objects']['objectId'];
            }
        }
        return $lists;
    }

    /** @param list<string> $lists @return list<string> */
    private static function lostDrawings(CdpSession $session, array $lists): array
    {
        if ($lists === []) {
            return [];
        }
        $named = $session->send('Runtime.callFunctionOn', ['objectId' => $lists[0], 'functionDeclaration' => self::lostDrawingsDeclaration(),
            'arguments' => array_map(static fn (string $one): array => ['objectId' => $one], $lists), 'returnByValue' => true]);
        if (isset($named['exceptionDetails'])) {
            throw new \RuntimeException('The page refused to name its lost WebGL drawings: ' . Json::encode($named['exceptionDetails']));
        }
        return $named['result']['value'] ?? [];
    }

    /** @return list<mixed> */
    private static function inEveryDocument(SeleniumPageDriver $driver, string $name): array
    {
        $documents = $driver->documents();
        $results = [$driver->evaluate(self::topOf($documents), self::capture($name), $name === 'note' ? [true] : [])];
        foreach (array_slice($documents, 1) as $document) {
            try {
                $results[] = $driver->evaluate($document, self::capture($name), []);
            } catch (\Exception $e) {
                if (!$driver->isPageChanging($e)) {
                    throw $e;
                }
                // A frame the page is changing (navigating, removed) is left out of the check.
            }
        }
        return $results;
    }

    /** @param list<PageDocument> $documents @param list<array<string, string>> $read @param list<mixed> $marked */
    private static function readFrames(SeleniumPageDriver $driver, array $documents, array &$read, array &$marked): void
    {
        $frames = array_values(array_filter($documents, static fn (PageDocument $d): bool => $d->depth > 0));
        usort($frames, static fn (PageDocument $a, PageDocument $b): int => $b->depth <=> $a->depth);
        foreach ($frames as $frame) {
            try {
                $element = $driver->hostOf($frame);
                $html = $driver->evaluate($frame, self::capture('serialize'), [[]]);
                if ($html === '') {
                    continue;
                }
                $mark = self::uuid();
                // An ATTRIBUTE navigates nothing — a srcdoc on the live frame would destroy its widget.
                $driver->evaluateOn($element, self::captureOn('markFrame'), [$mark]);
                $marked[] = $element;
                $read[] = ['mark' => $mark, 'html' => $html, 'url' => $frame->url];
            } catch (\Exception $e) {
                if (!$driver->isPageChanging($e)) {
                    throw $e;
                }
                // A frame the page is changing (navigating, removed) is left out of the check.
            }
        }
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    // --- The environment -----------------------------------------------------------------------------------------

    /** @return array<string, mixed> */
    private static function environmentOf(SeleniumPageDriver $driver): array
    {
        return $driver->evaluate(self::topOf($driver->documents()), self::capture('environment'), []);
    }

    private static function requireChromium(SeleniumPageDriver $driver): void
    {
        [$chromium, $name] = $driver->browser();
        if (!$chromium) {
            throw new UnsupportedBrowserException($name);
        }
    }

    /** @return array<string, mixed> */
    public static function readEnvironment(SeleniumPageDriver $driver): array
    {
        self::requireChromium($driver);
        $read = self::environmentOf($driver);
        if ($read['devicePixelRatio'] != 1) {
            throw new UnsupportedDensityException($read['devicePixelRatio']);
        }
        if (!($read['width'] > 0 && $read['height'] > 0 && ($read['language'] ?? '') !== '' && ($read['timezone'] ?? '') !== '')) {
            throw new \RuntimeException('The browser of the test gives no environment to open a launch in: ' . Json::encode($read));
        }
        return ['browser' => 'CHROMIUM', 'width' => (int) $read['width'], 'height' => (int) $read['height'], 'language' => $read['language'],
            'timezone' => $read['timezone'], 'colorScheme' => $read['dark'] ? 'DARK' : 'LIGHT'];
    }

    private static function requirePage(SeleniumPageDriver $driver): void
    {
        self::requireChromium($driver);
        $density = self::environmentOf($driver)['devicePixelRatio'];
        if ($density != 1) {
            throw new UnsupportedDensityException($density);
        }
    }

    // --- The zones -----------------------------------------------------------------------------------------------

    /** @param list<mixed> $ignore @param list<mixed> $check @return array<string, list<array<string, mixed>>>|null */
    private static function designateZones(SeleniumPageDriver $driver, array $ignore, array $check, ?Size $size): ?array
    {
        $zones = array_filter(['ignore' => self::designate($driver, 'ignore', $ignore, $size), 'check' => self::designate($driver, 'check', $check, $size)],
            static fn (array $found): bool => $found !== []);
        return $zones === [] ? null : $zones;
    }

    /** @param list<mixed> $designated @return list<array<string, mixed>> */
    private static function designate(SeleniumPageDriver $driver, string $kind, array $designated, ?Size $size): array
    {
        $zones = [];
        foreach ($designated as $zone) {
            [$described, $sets] = $driver->zoneSelectorSets($zone, $kind, self::capture('selectorSets'));
            if ($sets === []) {
                throw new ZoneNotFoundException($kind, $described, $size === null ? null : (string) $size);
            }
            foreach ($sets as $set) {
                if ($set === null) {
                    throw new \InvalidArgumentException("The zone to $kind $described designates an element of a frame: a zone is an element of the page itself");
                }
                $zones[] = ['selectorSet' => $set];
            }
        }
        if (count($zones) > self::MAX_ZONES) {
            throw new \InvalidArgumentException(sprintf('The zones to %s designate %d elements, more than the %d Delta-QA admits in a check', $kind, count($zones), self::MAX_ZONES));
        }
        return $zones;
    }

    // --- The resources -------------------------------------------------------------------------------------------

    /** The SHA-256 of bytes, lowercase hexadecimal — the form the gate compares. */
    public static function sha256Hex(string $data): string
    {
        return hash('sha256', $data);
    }

    /** The types the browser used, by page, as read at its checks: a later check finds the type of a copy the browser no longer lists. */
    private static ?\WeakMap $typesSeen = null;

    /** @return array{list<ReadResource>, list<string>} */
    public static function readResources(SeleniumPageDriver $driver, string $engineStyles): array
    {
        self::$typesSeen ??= new \WeakMap();
        self::$typesSeen[$driver] ??= new \ArrayObject();
        $browser = new BrowserView($driver, self::$typesSeen[$driver]);
        $read = [];
        $tried = [];
        $unreachable = [];
        $documents = $driver->documents();
        $top = self::topOf($documents);
        $userAgent = self::environmentOf($driver)['userAgent'];
        foreach ($documents as $document) {
            try {
                $cited = $driver->evaluate($document, self::capture('cited'), [$document->depth === 0 ? $engineStyles : '']);
                $following = $cited['urls'];
                while ($following !== []) {
                    $fresh = [];
                    foreach (array_unique($following) as $url) {
                        if (!isset($tried[$url])) {
                            $tried[$url] = true;
                            $fresh[] = $url;
                        }
                    }
                    [$answered, $missed] = self::readAll($driver, $document, $cited, $fresh, $browser, $userAgent);
                    array_push($unreachable, ...$missed);
                    $sheets = [];
                    foreach ($answered as $answer) {
                        $contentType = self::typed($answer, $browser->types);
                        if ($contentType === 'text/css') {
                            $sheets[] = ['base64' => base64_encode($answer->data), 'contentType' => $answer->contentTypeHeader, 'url' => $answer->finalUrl];
                        }
                        $read[$answer->url] = [$answer, $contentType];
                    }
                    $following = $sheets === [] ? [] : array_merge(...$driver->evaluate($top, self::capture('sheetsCited'), [$sheets]));
                }
            } catch (\Exception $e) {
                if (!$driver->isPageChanging($e)) {
                    throw $e;
                }
                // A document the page is changing is left, as the snapshot leaves it.
            }
        }
        return [self::frozen($driver, $top, array_values($read)), $unreachable];
    }

    /** @param list<array{Answered, ?string}> $read @return list<ReadResource> */
    private static function frozen(SeleniumPageDriver $driver, PageDocument $top, array $read): array
    {
        $head = $driver->evaluate($top, self::capture('headBytes'), []);
        $may = $read === [] ? [] : $driver->evaluate($top, self::capture('mayBeAnimated'),
            [array_map(static fn (array $entry): string => base64_encode(substr($entry[0]->data, 0, $head)), $read)]);
        $candidates = array_keys(array_filter($may, static fn (mixed $maybe): bool => $maybe === true));
        $stills = $candidates === [] ? [] : $driver->evaluate($top, self::capture('stills'),
            [array_map(static fn (int $index): string => base64_encode($read[$index][0]->data), $candidates)]);
        $stillOf = [];
        foreach ($candidates as $at => $index) {
            if (is_string($stills[$at] ?? null)) {
                $stillOf[$index] = $stills[$at];
            }
        }
        $resources = [];
        foreach ($read as $index => [$answer, $contentType]) {
            $svg = $stillOf[$index] ?? null;
            $data = $svg ?? $answer->data;
            $resources[] = new ReadResource($answer->url, $answer->status, $svg === null ? $contentType : self::ANIMATED_IMAGE_MESSAGE_TYPE, $data, self::sha256Hex($data));
        }
        return $resources;
    }

    private static function typed(Answered $answer, \ArrayObject $types): ?string
    {
        $fromSite = self::baseType($answer->contentTypeHeader);
        if ($fromSite !== '') {
            return $fromSite;
        }
        return $types[$answer->url] ?? $types[$answer->finalUrl] ?? null;
    }

    public static function baseType(string $header): string
    {
        return strtolower(trim(explode(';', $header, 2)[0]));
    }

    public static function originOf(string $url): string
    {
        $parsed = parse_url($url);
        $scheme = $parsed['scheme'] ?? '';
        $port = $parsed['port'] ?? null;
        $default = $port === null || [$scheme, $port] === ['http', 80] || [$scheme, $port] === ['https', 443];
        return "$scheme://" . ($parsed['host'] ?? '') . ($default ? '' : ":$port");
    }

    /** @param array<string, mixed> $cited @param list<string> $urls @return array{list<Answered>, list<string>} */
    private static function readAll(SeleniumPageDriver $driver, PageDocument $document, array $cited, array $urls, BrowserView $browser, string $userAgent): array
    {
        $read = [];
        $readAgain = [];
        foreach ($urls as $url) {
            $data = $browser->copyOf($url);
            if ($data === null) {
                $readAgain[] = $url;
            } else {
                self::add($read, self::kept($url, $url, 200, '', $data));
            }
        }
        $own = array_values(array_filter($readAgain, static fn (string $url): bool => self::originOf($url) === $cited['origin']));
        $byRequest = array_values(array_filter($readAgain, static fn (string $url): bool => self::originOf($url) !== $cited['origin']));
        foreach ($own === [] ? [] : $driver->evaluate($document, self::capture('readInPage'), [$own]) as $answer) {
            if (isset($answer['failure'])) {
                throw new ResourceUnreadableException($answer['url'], "the page's fetch failed — " . Json::encode($answer['failure']));
            }
            if (array_key_exists('refused', $answer) || array_key_exists('redirected', $answer)) {
                // Refused by the page (its Content Security Policy, or the network), or redirected: read outside the page.
                $byRequest[] = $answer['url'];
                continue;
            }
            self::add($read, self::kept($answer['url'], $answer['url'], (int) $answer['status'], $answer['contentType'], base64_decode($answer['base64'], true)));
        }
        $unreachable = [];
        foreach ($byRequest as $url) {
            $answer = self::readOutside($browser->session, $userAgent, $url, $cited['url']);
            if ($answer === false) {
                $unreachable[] = $url;
            } else {
                self::add($read, $answer);
            }
        }
        return [$read, $unreachable];
    }

    /** Reads an address outside the page as the browser would ask for it: its cookies, its user agent, the Referer of its policy; false when unreached. */
    private static function readOutside(CdpSession $session, string $userAgent, string $url, string $referrer): Answered|false|null
    {
        $address = $url;
        if (!self::isHttp($address)) {
            throw new ResourceUnreadableException($url, 'only an http(s) address is read outside the page');
        }
        for ($hop = 0; $hop <= self::MAX_REDIRECTIONS; $hop++) {
            $headers = ["User-Agent: $userAgent"];
            $cookie = self::cookieHeader($session, $address);
            if ($cookie !== '') {
                $headers[] = "Cookie: $cookie";
            }
            $referer = self::refererOf($referrer, $address);
            if ($referer !== null) {
                $headers[] = "Referer: $referer";
            }
            $responseHeaders = [];
            $data = '';
            $tooLarge = null;
            $curl = curl_init($address);
            curl_setopt_array($curl, [
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                // The whole exchange, from the connection to the last byte.
                CURLOPT_TIMEOUT => self::OUTSIDE_TIMEOUT_S,
                CURLOPT_ENCODING => '',
                CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$responseHeaders): int {
                    $parts = explode(':', $line, 2);
                    if (count($parts) === 2) {
                        $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                    }
                    return strlen($line);
                },
                // A size the answer declares beyond the limit stops it before its body.
                CURLOPT_MAXFILESIZE_LARGE => self::MAX_RESOURCE_BYTES,
                // The body is kept as it comes, cut beyond the size Delta-QA admits: a short count stops the transfer.
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$data, &$tooLarge): int {
                    if (strlen($data) + strlen($chunk) > self::MAX_RESOURCE_BYTES) {
                        $tooLarge = strlen($data) + strlen($chunk);
                        return 0;
                    }
                    $data .= $chunk;
                    return strlen($chunk);
                },
            ]);
            $done = curl_exec($curl);
            if ($done === false && curl_errno($curl) === CURLE_FILESIZE_EXCEEDED) {
                $tooLarge = (int) ($responseHeaders['content-length'] ?? self::MAX_RESOURCE_BYTES + 1);
            }
            if ($tooLarge !== null) {
                throw new ResourceTooLargeException($url, $tooLarge, self::MAX_RESOURCE_BYTES);
            }
            if ($done === false) {
                if (in_array(curl_errno($curl), self::UNREACHED, true)) {
                    return false;
                }
                throw new ResourceUnreadableException($url, "the SDK's request failed — " . curl_error($curl));
            }
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            $location = $responseHeaders['location'] ?? null;
            if (in_array($status, self::REDIRECTIONS, true) && $location !== null) {
                $address = self::resolve($address, $location);
                if (!self::isHttp($address)) {
                    throw new ResourceUnreadableException($url, "redirected outside http(s), to $address");
                }
                continue;
            }
            return self::kept($url, $address, $status, $responseHeaders['content-type'] ?? '', $data);
        }
        throw new ResourceUnreadableException($url, sprintf('more than %d redirections, the last to %s', self::MAX_REDIRECTIONS, $address));
    }

    private static function isHttp(string $address): bool
    {
        return in_array(strtolower((string) parse_url($address, PHP_URL_SCHEME)), ['http', 'https'], true);
    }

    /** An address a Location gives, against the address that answered it. */
    private static function resolve(string $base, string $location): string
    {
        if (parse_url($location, PHP_URL_SCHEME) !== null) {
            return $location;
        }
        $origin = self::originOf($base);
        if (str_starts_with($location, '//')) {
            return parse_url($base, PHP_URL_SCHEME) . ":$location";
        }
        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }
        $path = (string) parse_url($base, PHP_URL_PATH);
        return $origin . substr($path, 0, (int) strrpos($path, '/') + 1) . $location;
    }

    /** The Cookie header the browser would send: its cookies for the address, the longest path first (RFC 6265 § 5.4), then by name. */
    public static function cookieHeader(CdpSession $session, string $address): string
    {
        $cookies = $session->send('Network.getCookies', ['urls' => [$address]])['cookies'];
        usort($cookies, static fn (array $a, array $b): int => [strlen($b['path'] ?? ''), $a['name'] ?? ''] <=> [strlen($a['path'] ?? ''), $b['name'] ?? '']);
        return implode('; ', array_map(static fn (array $c): string => $c['name'] === '' ? $c['value'] : "{$c['name']}={$c['value']}", $cookies));
    }

    /** The Referer of the browser's default policy (strict-origin-when-cross-origin). */
    public static function refererOf(string $documentUrl, string $target): ?string
    {
        $scheme = parse_url($documentUrl, PHP_URL_SCHEME);
        if (!in_array($scheme, ['http', 'https'], true) || ($scheme === 'https' && parse_url($target, PHP_URL_SCHEME) === 'http')) {
            return null;
        }
        if (self::originOf($documentUrl) === self::originOf($target)) {
            return explode('#', $documentUrl, 2)[0];
        }
        return self::originOf($documentUrl) . '/';
    }

    private static function kept(string $url, string $finalUrl, int $status, string $contentTypeHeader, string|false $data): ?Answered
    {
        if ($data === false) {
            throw new ResourceUnreadableException($url, 'the page gave bytes that are not base64');
        }
        if ($status < 200 || $status >= 300 || $data === '') {
            return null;
        }
        return new Answered($url, $finalUrl, $status, $contentTypeHeader, $data);
    }

    /** @param list<Answered> $read */
    private static function add(array &$read, ?Answered $answer): void
    {
        if ($answer !== null) {
            $read[] = $answer;
        }
    }

    /** @param list<ReadResource> $resources */
    private static function sendMissing(VisionGate $gate, array $resources): void
    {
        if ($resources === []) {
            return;
        }
        if (count($resources) > self::MAX_RESOURCES) {
            throw new \InvalidArgumentException(sprintf('The page cites %d resources, more than the %d a check admits', count($resources), self::MAX_RESOURCES));
        }
        $byHash = [];
        foreach ($resources as $resource) {
            if (strlen($resource->data) > self::MAX_RESOURCE_BYTES) {
                throw new ResourceTooLargeException($resource->url, strlen($resource->data), self::MAX_RESOURCE_BYTES);
            }
            $byHash[$resource->sha256] ??= $resource;
        }
        foreach ($gate->declareResources(array_map('strval', array_keys($byHash))) as $digest) {
            $resource = $byHash[$digest];
            $gate->sendResource($digest, $resource->contentType ?? self::UNTYPED_BYTES, $resource->data, $resource->url);
        }
    }

    /** @return array<string, mixed> */
    private static function cited(ReadResource $resource): array
    {
        $entry = ['url' => $resource->url, 'method' => 'GET', 'requestBodyHash' => '', 'status' => $resource->status];
        if ($resource->contentType !== null) {
            $entry['contentType'] = $resource->contentType;
        }
        $entry['sha256'] = $resource->sha256;
        return $entry;
    }

    // --- The launches --------------------------------------------------------------------------------------------

    private const RESULT_TIMEOUT_S = 15 * 60;
    private const POLL_INTERVAL_S = 2;

    /** @param list<mixed> $ignore @param list<mixed> $check @return array<string, mixed> */
    private static function takePage(SeleniumPageDriver $driver, array $ignore, array $check, ?Size $size): array
    {
        self::requirePage($driver);
        $zones = self::designateZones($driver, $ignore, $check, $size);
        $snapshot = self::takeSnapshot($driver);
        [$resources, $unreachable] = self::readResources($driver, $snapshot['engineStyles']);
        return ['snapshot' => $snapshot, 'resources' => $resources, 'unreachable' => $unreachable, 'zones' => $zones];
    }

    public static function commitUrl(LaunchResult $result, string $commit): string
    {
        $suffix = "/comparisons/{$result->launchId}";
        if (!str_ends_with($result->comparisonUrl, $suffix)) {
            throw new \RuntimeException("Delta-QA gave launch {$result->launchId} the comparison address {$result->comparisonUrl}, not <app>$suffix: "
                . "the SDK cannot compose the link of commit $commit");
        }
        return substr($result->comparisonUrl, 0, -strlen($suffix)) . '/ci/commit/' . rawurlencode($commit);
    }

    /** @param list<Size> $sizes */
    private static function requireSizes(array $sizes): void
    {
        if ($sizes === []) {
            throw new \InvalidArgumentException('sizes is empty: declare at least one size, or leave sizes out to take the page at its own size');
        }
        $seen = [];
        foreach ($sizes as $size) {
            if ($size->width <= 0 || $size->height <= 0) {
                throw new \InvalidArgumentException("A size is two whole numbers of CSS points above 0, got $size");
            }
            if (isset($seen[(string) $size])) {
                throw new \InvalidArgumentException("The size $size is declared twice: each size is one launch");
            }
            $seen[(string) $size] = true;
        }
    }

    /**
     * Opens one launch per size, the page at its own size when none is declared.
     *
     * @param array<string, mixed> $request @param list<Size>|null $sizes @return list<array{Size, string}>
     */
    public static function openLaunches(VisionGate $gate, SeleniumPageDriver $driver, array $request, ?array $sizes): array
    {
        if ($sizes !== null) {
            self::requireSizes($sizes);
        }
        $environment = self::readEnvironment($driver);
        if (!isset($request['baseBranch']) || $request['baseBranch'] === ($request['branch'] ?? null)) {
            unset($request['baseBranch']);
        }
        $launches = [];
        foreach ($sizes ?? [new Size($environment['width'], $environment['height'])] as $size) {
            $opening = $request + ['environment' => ['width' => $size->width, 'height' => $size->height] + $environment];
            $launches[] = [$size, $gate->openLaunch($opening)['launchId']];
        }
        return $launches;
    }

    /** @param list<array{Size, string}> $launches @param list<mixed> $ignore @param list<mixed> $check @return list<SentCheck> */
    public static function check(VisionGate $gate, array $launches, bool $resizes, SeleniumPageDriver $driver, string $name, array $ignore, array $check): array
    {
        $taken = [];
        if ($resizes) {
            $before = $driver->viewport();
            try {
                foreach ($launches as [$size]) {
                    $driver->resize($size);
                    $taken[] = self::takePage($driver, $ignore, $check, $size);
                }
            } finally {
                $driver->resize($before);
            }
        } else {
            $taken[] = self::takePage($driver, $ignore, $check, null);
        }
        $unique = [];
        foreach ($taken as $page) {
            foreach ($page['resources'] as $resource) {
                $unique[$resource->sha256] ??= $resource;
            }
        }
        self::sendMissing($gate, array_values($unique));
        $sent = [];
        foreach ($launches as $at => [$size, $launchId]) {
            $page = $taken[$at];
            $request = ['name' => $name, 'url' => $page['snapshot']['url'], 'title' => $page['snapshot']['title'], 'html' => $page['snapshot']['html'],
                'engineStyles' => $page['snapshot']['engineStyles'], 'resources' => array_map([self::class, 'cited'], $page['resources'])];
            if ($page['zones'] !== null) {
                $request['zones'] = $page['zones'];
            }
            $added = $gate->addCheck($launchId, $request);
            $sent[] = new SentCheck($size, (int) $added['step'], $page['snapshot']['unreadableCanvases'], $page['unreachable']);
        }
        return $sent;
    }

    /** @param list<array{Size, string}> $launches @return list<LaunchResult> */
    public static function close(VisionGate $gate, array $launches): array
    {
        foreach ($launches as [, $launchId]) {
            try {
                $gate->closeLaunch($launchId);
            } catch (DeltaQaApiException $refused) {
                if ($refused->errorCode !== 'LAUNCH_CLOSED') {
                    throw $refused;
                }
                // Already closed by Delta-QA: its result is read the same way.
            }
        }
        return array_map(static function (array $launch) use ($gate): LaunchResult {
            [$size, $launchId] = $launch;
            $read = self::waitForResult($gate, $launchId);
            return new LaunchResult($size, $launchId, $read['result'], ($read['isNew'] ?? false) === true, $read['comparisonUrl']);
        }, $launches);
    }

    /** @return array<string, mixed> */
    private static function waitForResult(VisionGate $gate, string $launchId): array
    {
        $deadline = hrtime(true) / 1e9 + self::RESULT_TIMEOUT_S;
        $last = null;
        while (true) {
            $remaining = $deadline - hrtime(true) / 1e9;
            if ($remaining <= 0) {
                throw new LaunchResultTimeoutException($launchId, self::RESULT_TIMEOUT_S, $last);
            }
            $read = $gate->readLaunch($launchId, $remaining);
            $last = $read['result'];
            if ($last !== 'RUNNING') {
                return $read;
            }
            usleep((int) (min(self::POLL_INTERVAL_S, max($deadline - hrtime(true) / 1e9, 0)) * 1e6));
        }
    }
}

/** @internal The browser's own copies of the page's images and fonts, read by Chromium's protocol. */
final class BrowserView
{
    public readonly CdpSession $session;
    /** @var array<string, array<string, string>> */
    private array $held = [];
    private bool $received = false;
    private bool $enabled = false;

    public function __construct(private readonly SeleniumPageDriver $driver, public readonly \ArrayObject $types)
    {
        $this->session = $driver->openCdp();
        $this->walk($this->session->send('Page.getResourceTree', [])['frameTree']);
    }

    /** @param array<string, mixed> $tree */
    private function walk(array $tree): void
    {
        $frameId = $tree['frame']['id'];
        foreach ($tree['resources'] ?? [] as $resource) {
            $address = explode('#', $resource['url'], 2)[0];
            $kind = Relay::baseType($resource['mimeType'] ?? '');
            if ($kind !== '') {
                $this->types[$address] = $kind;
            }
            if (in_array($resource['type'], ['Image', 'Font'], true) && empty($resource['failed']) && empty($resource['canceled']) && !isset($this->held[$address])) {
                $this->held[$address] = ['frameId' => $frameId, 'url' => $resource['url']];
            }
        }
        foreach ($tree['childFrames'] ?? [] as $child) {
            $this->walk($child);
        }
    }

    public function copyOf(string $url): ?string
    {
        $where = $this->held[$url] ?? null;
        if ($where === null) {
            return null;
        }
        if (!$this->received) {
            $this->documentsReceived($url);
            $this->received = true;
        }
        try {
            if (!$this->enabled) {
                // Never disabled after: under Selenium the session is ChromeDriver's own, and disabling the Page domain would break the driver.
                $this->session->send('Page.enable', []);
                $this->enabled = true;
            }
            $content = $this->session->send('Page.getResourceContent', $where);
        } catch (\Exception $e) {
            // The protocol's refusal is read: no copy, or a named failure.
            foreach (['Content unavailable', 'No resource with given URL found'] as $marker) {
                if (str_contains($e->getMessage(), $marker)) {
                    return null;
                }
            }
            throw new ResourceUnreadableException($url, "the browser's copy could not be read — {$e->getMessage()}", $e);
        }
        if (($content['base64Encoded'] ?? false) !== true) {
            throw new ResourceUnreadableException($url, 'the browser gave its copy as text, not as the bytes it received');
        }
        return base64_decode($content['content'], true) ?: throw new ResourceUnreadableException($url, "the browser's copy is not base64");
    }

    private function documentsReceived(string $url): void
    {
        foreach ($this->driver->documents() as $document) {
            try {
                $this->driver->documentReceived($document);
            } catch (DocumentStillReceivingException $still) {
                throw new ResourceUnreadableException($url, 'the browser gives its copy once every document of the page is received, and the frame '
                    . "{$still->documentUrl} was still receiving its document at the page load timeout — {$still->getMessage()}", $still);
            } catch (\Exception $e) {
                if (!$this->driver->isPageChanging($e)) {
                    throw $e;
                }
                // A document leaving the page is not waited for.
            }
        }
    }
}

/** @internal A session of Chromium's protocol on the page. */
interface CdpSession
{
    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function send(string $method, array $params): array;
}
