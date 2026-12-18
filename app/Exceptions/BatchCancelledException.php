<?php

namespace App\Exceptions;

// Thrown when the cancel-check closure signals that the parent batch was
// cancelled while the AI provider was mid-retry. The job catches this and
// increments skipped_count instead of error_count.
class BatchCancelledException extends \RuntimeException {}
