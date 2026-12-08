<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * An Eru note embed that can't be resolved: a missing note or heading, an
 * unsupported embed form, a cycle, or nesting that runs too deep. Raised
 * loudly on purpose: a half-resolved resume template reaching the LLM is how
 * fabricated resumes happened in v2.
 */
class EruEmbedException extends RuntimeException {}
