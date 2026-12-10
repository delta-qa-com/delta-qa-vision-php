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
     * @param list<Size>|null $sizes one check per size; none declared, the page is taken at its own size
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

/** Delta-QA Vision for PHP: a php-webdriver test (Chrome, Chromium, Edge) sends its pages to Delta-QA, each check alone. */
final class Vision
{
    /**
     * Opens a Vision test on the page of a php-webdriver test: its settings are kept, nothing is sent. The key and the
     * server are read from the environment, or from $env.
     *
     * @param array<string, string>|null $env
     */
    public static function open(RemoteWebDriver $driver, VisionSettings $settings, ?array $env = null): VisionTest
    {
        $gate = VisionGate::fromEnvironment($env ?? getenv());
        if ($settings->sizes !== null) {
            Relay::requireSizes($settings->sizes);
        }
        $request = [];
        if ($settings->app !== null) {
            $request['appName'] = $settings->app;
        }
        $request += ['testKey' => $settings->id, 'testName' => $settings->name, 'commit' => $settings->commit, 'branch' => $settings->branch];
        if ($settings->tag !== null) {
            $request['tag'] = $settings->tag;
        }
        if ($settings->baseBranch !== null && $settings->baseBranch !== $settings->branch) {
            $request['baseBranch'] = $settings->baseBranch;
        }
        return new VisionTest($gate, new SeleniumPageDriver($driver), $request, $settings->sizes);
    }
}

/** An open Vision test: each check is taken and sent alone, at each size; Delta-QA compares it in the background. */
final class VisionTest
{
    /** @param array<string, string> $request @param list<Size>|null $sizes @internal */
    public function __construct(private readonly VisionGate $gate, private readonly SeleniumPageDriver $driver, private readonly array $request,
                                private readonly ?array $sizes)
    {
    }

    /** Takes the page at each size and sends it as the check $name: required, a text that is not empty; a name sent again
     * in the test is sent again, the last check of a name replacing the former one. */
    public function check(string $name, ?CheckSettings $settings = null): VisionCheck
    {
        if ($name === '') {
            throw new \InvalidArgumentException('A check of the Vision API needs its name, a text that is not empty');
        }
        $settings ??= new CheckSettings();
        $region = $settings->region === null ? [] : [$settings->region];
        return new VisionCheck($name, Relay::check($this->gate, $this->request, $this->sizes, $this->driver, $name, array_values($settings->ignore), $region));
    }
}
