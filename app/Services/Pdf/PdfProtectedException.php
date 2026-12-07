<?php

namespace App\Services\Pdf;

use RuntimeException;

/**
 * Raised when a confidential PDF cannot be protected.
 *
 * Separate from a generic RuntimeException so a caller can tell "this server
 * has no PDF key configured" from an ordinary bug, and answer with an explicit
 * refusal instead of a generic 500. The distinction is the whole point of
 * policy §3.4: a confidential document that goes out unencrypted is a leak
 * reported as a success, while an explicit refusal is a failure somebody sees.
 *
 * Lives in its own file rather than beside PdfPassword because PSR-4 autoloading
 * maps one class per file — a second class in PdfPassword.php would only be
 * loadable by accident, on a code path that had already touched the first.
 */
final class PdfProtectedException extends RuntimeException
{
}
