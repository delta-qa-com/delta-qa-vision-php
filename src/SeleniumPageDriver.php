<?php

declare(strict_types=1);

namespace DeltaQa\Vision;

use Facebook\WebDriver\Chrome\ChromeDevToolsDriver;
use Facebook\WebDriver\Exception\NoSuchFrameException;
use Facebook\WebDriver\Exception\StaleElementReferenceException;
use Facebook\WebDriver\Remote\RemoteExecuteMethod;
use Facebook\WebDriver\Remote\RemoteWebDriver;
use Facebook\WebDriver\Remote\RemoteWebElement;
use Facebook\WebDriver\WebDriverBy;
use Facebook\WebDriver\WebDriverElement;

/**
 * The page of a php-webdriver test as the relay takes it — the steps of the selenium-webdriver adapter of the JavaScript
 * SDK, the same in every WebDriver SDK. WebDriver evaluates in one document at a time: the adapter switches to a frame by
 * its tag, a frame of another origin included, comes back to the top document after each call — where the test must be
 * when it checks — and takes off the mark ChromeDriver leaves on each frame tag it switched into. Chromium's protocol is
 * ChromeDriver's (ChromeDevToolsDriver).
 *
 * @internal
 */
final class SeleniumPageDriver
{
    private const FRAME_TAGS = <<<'JS'
        const tags = [];
        const walk = (root) => {
          for (const element of root.querySelectorAll("*")) {
            if (element.localName === "iframe" || element.localName === "frame") tags.push(element);
            if (element.shadowRoot) walk(element.shadowRoot);
          }
        };
        walk(document);
        return tags;
        JS;
    private const DRIVER_MARK = 'cd_frame_id_';
    private const ELEMENT_KEY = 'element-6066-11e4-a52e-4f735466cecf';
    private const CHROMIUM = '/^(chrome|chromium|msedge|microsoftedge|chrome-headless-shell)$/i';
    private const CHANGING = ['stale element', 'no such frame', 'execution context was destroyed'];
    public const RESIZE_TIMEOUT_MS = 10_000;
    /** The resize listener is named on the window, so that the page is left without it on every path. */
    private const LISTEN_RESIZE = 'window.__deltaQaResized = new Promise((resolve) => { '
        . 'window.__deltaQaOnResize = () => resolve(true); '
        . "window.addEventListener('resize', window.__deltaQaOnResize, { once: true }); });";
    private const WAIT_RESIZE = 'return Promise.race([window.__deltaQaResized, '
        . 'new Promise((resolve) => { window.__deltaQaResizeTimer = setTimeout(() => resolve(false), '
        . self::RESIZE_TIMEOUT_MS . '); })]);';
    private const FORGET_RESIZE = "if (window.__deltaQaOnResize) window.removeEventListener('resize', window.__deltaQaOnResize); "
        . 'clearTimeout(window.__deltaQaResizeTimer); '
        . 'delete window.__deltaQaOnResize; delete window.__deltaQaResized; delete window.__deltaQaResizeTimer;';

    private ?Size $natural = null;

    public function __construct(private readonly RemoteWebDriver $driver)
    {
    }

    /** @return array{bool, string} */
    public function browser(): array
    {
        $capabilities = $this->driver->getCapabilities();
        $name = (string) $capabilities->getBrowserName();
        return [preg_match(self::CHROMIUM, $name) === 1, trim($name . ' ' . $capabilities->getVersion())];
    }

    public function url(): string
    {
        return $this->driver->getCurrentURL();
    }

    public function title(): string
    {
        return $this->driver->getTitle();
    }

    /** @return list<PageDocument> */
    public function documents(): array
    {
        $this->requireTop();
        $documents = [new PageDocument((string) $this->driver->executeScript('return document.URL'), 0, [])];
        $this->walk([], $documents);
        return $documents;
    }

    /** @param list<int> $path @param list<PageDocument> $documents */
    private function walk(array $path, array &$documents): void
    {
        $tags = $this->within($path, fn () => $this->driver->executeScript(self::FRAME_TAGS));
        foreach (array_keys($tags) as $rank) {
            $child = [...$path, $rank];
            try {
                $url = (string) $this->within($child, fn () => $this->driver->executeScript('return document.URL'));
            } catch (\Exception $e) {
                if ($this->isPageChanging($e)) {
                    continue; // a frame the page is changing is left
                }
                throw $e;
            }
            $documents[] = new PageDocument($url, count($child), $child);
            $this->walk($child, $documents);
        }
    }

    /** @param list<mixed> $args */
    public function evaluate(PageDocument $document, PageFunction $function, array $args): mixed
    {
        return $this->within($document->handle, fn () => $this->driver->executeScript(self::script($function, 1), [$args]));
    }

    /** @return array{list<int>, array<string, string>} the parent document's way, and the frame tag there */
    public function hostOf(PageDocument $document): array
    {
        $path = $document->handle;
        $parent = array_slice($path, 0, -1);
        $tags = $this->within($parent, fn () => $this->driver->executeScript(self::FRAME_TAGS));
        $rank = $path[count($path) - 1];
        if ($rank >= count($tags)) {
            throw new NoSuchFrameException("Frame was detached: the frame {$document->url} has no tag in its parent any more");
        }
        return [$parent, $tags[$rank]];
    }

    /** @param array{list<int>, array<string, string>} $element @param list<mixed> $args */
    public function evaluateOn(array $element, PageFunction $function, array $args): mixed
    {
        [$parent, $tag] = $element;
        return $this->within($parent, fn () => $this->driver->executeScript(self::script($function, 2), [$tag, $args]));
    }

    public function documentReceived(PageDocument $document): void
    {
        $timeoutMs = (int) $this->driver->executeCustomCommand('/session/:sessionId/timeouts', 'GET')['pageLoad'];
        $deadline = hrtime(true) / 1e6 + $timeoutMs;
        while (true) {
            $state = $this->within($document->handle, fn () => $this->driver->executeScript('return document.readyState'));
            if ($state !== 'loading') {
                return;
            }
            if (hrtime(true) / 1e6 > $deadline) {
                throw new DocumentStillReceivingException($document->url, "still loading after the page load timeout of $timeoutMs ms");
            }
            usleep(50_000);
        }
    }

    public function openCdp(): CdpSession
    {
        [$chromium] = $this->browser();
        if (!$chromium) {
            throw new \LogicException('This WebDriver gives no access to Chromium\'s protocol: Delta-QA Vision takes the page through it'
                . ' — drive Chrome, Chromium or Edge with ChromeDriver or EdgeDriver');
        }
        $devTools = new ChromeDevToolsDriver($this->driver);
        return new class($devTools) implements CdpSession {
            public function __construct(private readonly ChromeDevToolsDriver $devTools)
            {
            }

            public function send(string $method, array $params): array
            {
                return $this->devTools->execute($method, $params) ?? [];
            }
        };
    }

    public function viewport(): Size
    {
        [$width, $height] = $this->driver->executeScript('return [window.innerWidth, window.innerHeight]');
        return new Size((int) $width, (int) $height);
    }

    public function resize(Size $size): void
    {
        $current = $this->viewport();
        if ($current->equals($size)) {
            return;
        }
        $this->natural ??= $current;
        $session = $this->openCdp();
        $this->driver->executeScript(self::LISTEN_RESIZE);
        try {
            if ($this->natural->equals($size)) {
                // Back to the size the page had: the emulation is taken off, the window shows the page again.
                $session->send('Emulation.clearDeviceMetricsOverride', []);
                $this->natural = null;
            } else {
                // The size of the page itself, not of the window: what Playwright and Puppeteer set too.
                $session->send('Emulation.setDeviceMetricsOverride', ['width' => $size->width, 'height' => $size->height, 'deviceScaleFactor' => 1, 'mobile' => false]);
            }
            if ($this->driver->executeScript(self::WAIT_RESIZE) !== true) {
                throw new \RuntimeException("The page never applied the size $size: no resize event came within " . self::RESIZE_TIMEOUT_MS . ' ms');
            }
        } finally {
            $this->driver->executeScript(self::FORGET_RESIZE);
        }
    }

    /**
     * The selector sets of the elements a zone designates. They come back as JSON text, read as objects: a PHP array
     * cannot tell an empty object from an empty list, and a set travels to Delta-QA as the page wrote it.
     *
     * @return array{string, list<\stdClass|null>}
     */
    public function zoneSelectorSets(mixed $zone, string $kind, PageFunction $function): array
    {
        $this->requireTop();
        if (is_string($zone)) {
            $described = "css selector \"$zone\"";
            $elements = $this->driver->findElements(WebDriverBy::cssSelector($zone));
        } elseif ($zone instanceof WebDriverBy) {
            $described = $zone->getMechanism() . ' "' . $zone->getValue() . '"';
            $elements = $this->driver->findElements($zone);
        } elseif ($zone instanceof WebDriverElement) {
            $described = 'element ' . $zone->getID();
            try {
                $connected = $this->driver->executeScript(self::script(Relay::capture('connected'), 1), [[$zone]]);
            } catch (StaleElementReferenceException) {
                return [$described, []];
            }
            $elements = $connected[0] === true ? [$zone] : [];
        } else {
            throw new \InvalidArgumentException('A zone of a php-webdriver test is a CSS selector, a WebDriverBy or a WebDriverElement, got ' . get_debug_type($zone));
        }
        if ($elements === []) {
            return [$described, []];
        }
        $text = $this->driver->executeScript('return JSON.stringify((function (' . implode(', ', $function->params) . ") {\n{$function->body}\n}).call(null, arguments[0]));",
            [[$elements]]);
        return [$described, json_decode($text, false, 512, JSON_THROW_ON_ERROR)];
    }

    public function isPageChanging(\Throwable $error): bool
    {
        if ($error instanceof StaleElementReferenceException || $error instanceof NoSuchFrameException) {
            return true;
        }
        $message = strtolower($error->getMessage());
        foreach (self::CHANGING as $marker) {
            if (str_contains($message, $marker)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Runs the call in the document at the path, then comes back to the top document, taking ChromeDriver's marks off.
     *
     * @param list<int> $path
     */
    private function within(array $path, callable $call): mixed
    {
        $reached = 0;
        try {
            $reached = $this->switchTo($path);
            return $call();
        } finally {
            if ($path !== []) {
                $this->driver->switchTo()->defaultContent();
                // The deepest mark first: reaching a parent marks again the tags above it, taken off after.
                for ($level = $reached - 1; $level >= 0; $level--) {
                    $this->switchTo(array_slice($path, 0, $level));
                    $this->driver->executeScript(str_replace('return tags;', '', self::FRAME_TAGS) . "\ntags[arguments[0]]?.removeAttribute('" . self::DRIVER_MARK . "');",
                        [$path[$level]]);
                    $this->driver->switchTo()->defaultContent();
                }
            }
        }
    }

    /** @param list<int> $path */
    private function switchTo(array $path): int
    {
        $reached = 0;
        foreach ($path as $rank) {
            $tags = $this->driver->executeScript(self::FRAME_TAGS);
            if ($rank >= count($tags)) {
                throw new NoSuchFrameException('no such frame: the frame tag left the page');
            }
            $this->driver->switchTo()->frame(new RemoteWebElement(new RemoteExecuteMethod($this->driver), $tags[$rank][self::ELEMENT_KEY], true));
            $reached++;
        }
        return $reached;
    }

    /** The test checks from the top document: the adapter could not give a frame back, which WebDriver does not name. */
    private function requireTop(): void
    {
        if ($this->driver->executeScript('return window === window.top') !== true) {
            throw new \LogicException('The test is in a frame ($driver->switchTo()->frame()): check from the top document, '
                . 'after $driver->switchTo()->defaultContent()');
        }
    }

    /** A function of the page called by WebDriver: its source, then the arguments of executeScript. */
    private static function script(PageFunction $function, int $arity): string
    {
        $args = implode(', ', array_map(static fn (int $index): string => "arguments[$index]", range(0, $arity - 1)));
        return 'return (function (' . implode(', ', $function->params) . ") {\n{$function->body}\n}).call(null, $args);";
    }
}
