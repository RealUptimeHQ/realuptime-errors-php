<?php

declare(strict_types=1);

namespace RealUptime\Errors;

/** @internal */
final class Scope
{
    /** @var array<int, array<string, mixed>> */
    public array $breadcrumbs = [];
    public int $breadcrumbsEvicted = 0;
    public int $startedAfterCoroutine = 0;

    /** @var array<string, string>|null */
    public ?array $user = null;

    /**
     * @param array<string, string> $tags
     * @param array<string, string> $context
     */
    public function __construct(public array $tags = [], public array $context = [], public ?self $start = null)
    {
    }
}
