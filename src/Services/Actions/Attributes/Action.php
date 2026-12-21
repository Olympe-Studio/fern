<?php declare(strict_types=1);

namespace Fern\Core\Services\Actions\Attributes;

use Attribute;

/**
 * Marks a public method of a controller (or of its parents and traits) as an action the browser can call.
 *
 * In a file that also imports the request's `Fern\Core\Services\Actions\Action`, import one of them under
 * another name, or write `#[\Fern\Core\Services\Actions\Attributes\Action]`.
 */
#[Attribute(Attribute::TARGET_METHOD)]
class Action {
}
