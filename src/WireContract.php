<?php

declare(strict_types=1);

namespace RealUptime\Errors;

/**
 * The Errors wire contract (the internal-docs repo's errors-plan.md, "The SDKs: two languages,
 * one contract"), ported from errors-js/types.ts. DUPLICATED, not
 * imported, same convention as the JS and Python SDKs: this package ships
 * into customer processes and its dependency graph must stay auditable at
 * a glance. tests/WireContractTest.php pins every constant against the
 * JS source of truth.
 */
final class WireContract
{
    public const SDK_NAME = 'realuptime-errors-php';
    public const SDK_VERSION = '0.1.5'; // x-release-please-version

    public const MAX_EVENTS_PER_BATCH = 50;
    public const MAX_MESSAGE_LENGTH = 4000;
    public const MAX_FRAMES_PER_EVENT = 50;
    public const MAX_STRING_LENGTH = 512;
    public const MAX_BREADCRUMBS_PER_EVENT = 20;
    public const MAX_BREADCRUMB_DATA_ENTRIES = 10;
    public const BUFFER_MAX = 200;
    /** The intake's body limit (maxErrorsIngestBodyBytes in its errors_parse.go). */
    public const MAX_BATCH_BYTES = 16 * 1024 * 1024;

    // v2 (REA-182) caps, mirrored from errors-js/types.ts.
    public const MAX_TAGS_PER_EVENT = 20;
    public const MAX_CONTEXT_ENTRIES = 20;
    public const MAX_CONTEXT_KEY_LENGTH = 64;
    public const MAX_LOCAL_VARS_PER_FRAME = 20;
    public const MAX_LOCAL_VAR_LENGTH = 256;
    public const MAX_CONTEXT_BYTES = 4096;
    public const HARD_MAX_MAP_ENTRIES = 200;

    private function __construct()
    {
    }
}
