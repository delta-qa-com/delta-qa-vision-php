<?php

declare(strict_types=1);

// What the SDK throws, the same refusals as every Vision SDK: a test catches each by its class.

namespace DeltaQa\Vision;

/** The environment does not let the SDK reach Delta-QA: a variable is missing or wrong — named, never its value. */
final class DeltaQaConfigurationException extends \RuntimeException
{
    public function __construct(string $message, public readonly string $variable)
    {
        parent::__construct($message);
    }
}

/** A refusal answered by Delta-QA, or an answer the SDK cannot read: its code, and the ticket to quote. Never the API key. */
final class DeltaQaApiException extends \RuntimeException
{
    /** @param array<string, mixed> $params */
    public function __construct(string $message, public readonly int $status, public readonly ?string $errorCode = null,
                                public readonly ?string $ticket = null, public readonly array $params = [])
    {
        parent::__construct($message);
    }
}

/** Delta-QA could not be reached: no answer came, the network said why. */
final class DeltaQaUnreachableException extends \RuntimeException
{
}

/** The wait for the result of a closed launch ran out: Delta-QA still compares it; the launch keeps running there. */
final class LaunchResultTimeoutException extends \RuntimeException
{
    public function __construct(public readonly string $launchId, float $timeoutS, ?string $lastResult)
    {
        $last = $lastResult === null ? '' : " (last read: $lastResult)";
        parent::__construct(sprintf('Delta-QA has not decided launch %s within %d ms%s: the launch keeps running on Delta-QA', $launchId, (int) ($timeoutS * 1000), $last));
    }
}

/** A resource the page cites could not be read, for another reason than the network: nothing is sent. */
final class ResourceUnreadableException extends \RuntimeException
{
    public function __construct(public readonly string $url, string $reason, ?\Throwable $previous = null)
    {
        parent::__construct("The resource $url could not be read: $reason", 0, $previous);
    }
}

/** A resource is larger than Delta-QA admits in a check: nothing is sent. */
final class ResourceTooLargeException extends \RuntimeException
{
    public function __construct(string $url, int $size, int $limit)
    {
        parent::__construct("The resource $url weighs $size bytes, more than the $limit bytes Delta-QA admits");
    }
}

/** A zone of a check designates no element of the page: nothing is sent. */
final class ZoneNotFoundException extends \RuntimeException
{
    public function __construct(string $kind, string $zone, ?string $size)
    {
        parent::__construct("The zone to $kind $zone designates no element of the page" . ($size === null ? '' : " at the size $size"));
    }
}

/** The browser of the test is not at a device pixel ratio of 1: Delta-QA compares pages at a device pixel ratio of 1 only. Nothing is sent. */
final class UnsupportedDensityException extends \RuntimeException
{
    public function __construct(float|int $devicePixelRatio)
    {
        parent::__construct("The browser of the test is at a device pixel ratio of $devicePixelRatio: Delta-QA compares pages at a device pixel ratio of 1 only"
            . ' — give the browser --force-device-scale-factor=1');
    }
}

/** The browser of the test is not Chrome, Chromium or Edge, the browsers Delta-QA Vision captures a page in: nothing is opened. */
final class UnsupportedBrowserException extends \RuntimeException
{
    public const ERROR_CODE = 'DELTAQA_UNSUPPORTED_BROWSER';

    public function __construct(string $browser)
    {
        parent::__construct("Delta-QA Vision captures the page in Chrome, Chromium or Edge. This test runs in $browser: run it under Chrome.");
    }
}

/** A check of the Vision test already has this name: the name pairs a check with its reference. Nothing is taken. */
final class DuplicateCheckNameException extends \InvalidArgumentException
{
    public function __construct(string $name)
    {
        parent::__construct("The Vision test already has a check named $name: give each check of a test its own name");
    }
}

/** A launch of the Vision test was not passed: a difference awaits a judgment, or Delta-QA failed it. */
final class VisionTestFailedException extends \RuntimeException
{
    public function __construct(public readonly VisionResults $results)
    {
        $launches = implode(', ', array_map(static fn (LaunchResult $launch): string => "{$launch->size} {$launch->result}", $results->launches));
        parent::__construct("Delta-QA did not pass the Vision test {$results->testName}: $launches — judge it in Delta-QA: {$results->commitUrl}");
    }
}

/** A document of the page was still being received at the page load timeout of the test. */
final class DocumentStillReceivingException extends \RuntimeException
{
    public function __construct(public readonly string $documentUrl, string $message)
    {
        parent::__construct($message);
    }
}
