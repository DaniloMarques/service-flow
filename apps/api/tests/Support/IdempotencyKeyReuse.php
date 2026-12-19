<?php

namespace Tests\Support;

use RuntimeException;

/** Stand-in for the 422 idempotency_key_reuse problem of data-model.md 5.2. */
final class IdempotencyKeyReuse extends RuntimeException {}
