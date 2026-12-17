<?php

namespace App\Services\Till;

use RuntimeException;

/** A pinned ticket's content could not be read. The ticket itself is untouched. */
final class TicketDecodeException extends RuntimeException {}
