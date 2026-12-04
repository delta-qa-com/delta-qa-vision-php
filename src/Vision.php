<?php

declare(strict_types=1);

namespace DeltaQa\Vision;

use Facebook\WebDriver\Remote\RemoteWebDriver;

/** A Vision test: its id (its reference across runs), its name, the commit and the branch it tests; its tag and base branch. */
final class VisionSettings
{
    /** The branch tested, as the CI gives it: never empty. */
    public readonly string $branch;

    /**
     * @param string|false|null $branch required: the branch tested, as the CI gives it — false or null (an unset variable) is refused
     * @param list<Size>|null $sizes one launch per size; none declared, the page is taken at its own size
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $commit,
        string|false|null $branch,
        public readonly ?string $tag = null,
        public readonly ?string $baseBranch = null,
        public readonly ?string $app = null,
        public readonly ?array $sizes = null,
    ) {
        foreach (['id' => $id, 'name' => $name, 'commit' => $commit] as $setting => $value) {
            if ($value === '') {
                throw new \InvalidArgumentException("The setting $setting of a Vision test is a text that is not empty");
            }
        }
        if (!is_string($branch) || $branch === '') {
            throw new \InvalidArgumentException('The setting branch of a Vision test is required, a text that is not empty — the branch tested, '
                . 'e.g. GITHUB_HEAD_REF; got ' . match ($branch) { null => 'null', false => 'false', default => 'an empty text' });
        }
        $this->branch = $branch;
        foreach (['tag' => $tag, 'baseBranch' => $baseBranch, 'app' => $app] as $setting => $value) {
            if ($value === '') {
                throw new \InvalidArgumentException("The setting $setting of a Vision test is a text that is not empty, or null when there is none");
            }
        }
    }
}

/** What a check leaves out (ignore: zones) or looks at alone (region: one zone). A zone is a CSS selector, a WebDriverBy or a WebDriverElement. */
final class CheckSettings
{
    /** @param list<mixed> $ignore */
    public function __construct(public readonly array $ignore = [], public readonly mixed $region = null)
    {
    }
}

/** A check of the test: its name, and what each size sent. */
final class VisionCheck
{
    /** @param list<SentCheck> $sizes */
    public function __construct(public readonly string $name, public readonly array $sizes)
    {
    }
}

/** The verdicts of a Vision test, and the link of its commit in Delta-QA. */
final class VisionResults
{
    /** @param list<LaunchResult> $launches */
    public function __construct(public readonly string $testName, public readonly string $commit, public readonly string $commitUrl, public readonly array $launches)
    {
    }
}

/** Delta-QA Vision for PHP: a php-webdriver test (Chrome, Chromium, Edge) sends its pages to Delta-QA and reads the verdict. */
final class Vision
{
    /**
     * Opens a Vision test on the page of a php-webdriver test: one launch per size, the page at its own size when none is
     * declared. The key and the server are read from the environment, or from $env.
     *
     * @param array<string, string>|null $env
     */
    public static function open(RemoteWebDriver $driver, VisionSettings $settings, ?array $env = null): VisionTest
    {
        $gate = VisionGate::fromEnvironment($env ?? getenv());
        $page = new SeleniumPageDriver($driver);
        $request = [];
        if ($settings->app !== null) {
            $request['appName'] = $settings->app;
        }
        $request += ['testKey' => $settings->id, 'testName' => $settings->name, 'commit' => $settings->commit, 'branch' => $settings->branch];
        foreach (['tag' => $settings->tag, 'baseBranch' => $settings->baseBranch] as $key => $value) {
            if ($value !== null) {
                $request[$key] = $value;
            }
        }
        return new VisionTest($gate, $page, Relay::openLaunches($gate, $page, $request, $settings->sizes), $settings->sizes !== null, $settings->name, $settings->commit);
    }
}

/** An open Vision test: its checks, then its close, which waits for the verdict and throws when a launch is not passed. */
final class VisionTest
{
    private const PASSING = ['NEW', 'PASSED'];
    /** @var array<string, true> */
    private array $names = [];
    private ?VisionResults $closed = null;
    private ?\Throwable $failure = null;

    /** @param list<array{Size, string}> $launches @internal */
    public function __construct(private readonly VisionGate $gate, private readonly SeleniumPageDriver $driver, private readonly array $launches,
                                private readonly bool $resizes, private readonly string $name, private readonly string $commit)
    {
    }

    public function isClosed(): bool
    {
        return $this->closed !== null || $this->failure !== null;
    }

    public function check(string $name, ?CheckSettings $settings = null): VisionCheck
    {
        if ($name === '') {
            throw new \InvalidArgumentException('A check of the Vision API needs its name, a text that is not empty');
        }
        if ($this->isClosed()) {
            throw new \LogicException('check after close: this Vision test is closed — open another one');
        }
        if (isset($this->names[$name])) {
            throw new DuplicateCheckNameException($name);
        }
        $this->names[$name] = true;
        $settings ??= new CheckSettings();
        $region = $settings->region === null ? [] : [$settings->region];
        return new VisionCheck($name, Relay::check($this->gate, $this->launches, $this->resizes, $this->driver, $name, array_values($settings->ignore), $region));
    }

    /** Closes the launches and waits for their verdict; a second call gives the same results, or throws the same failure. */
    public function close(): VisionResults
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }
        if ($this->closed !== null) {
            return $this->closed;
        }
        try {
            $read = Relay::close($this->gate, $this->launches);
        } catch (\Throwable $e) {
            $this->failure = $e; // the failure of the close is kept for a second call, then thrown again
            throw $e;
        }
        $results = new VisionResults($this->name, $this->commit, Relay::commitUrl($read[0], $this->commit), $read);
        foreach ($read as $launch) {
            if (!in_array($launch->result, self::PASSING, true)) {
                throw $this->failure = new VisionTestFailedException($results);
            }
        }
        return $this->closed = $results;
    }
}
