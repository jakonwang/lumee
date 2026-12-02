<?php

namespace App\Assistant;

use RuntimeException;

/** One shopper asked the shopping assistant too many questions today (ShoppingAssistant::PER_VISITOR_DAILY). */
class AssistantLimitException extends RuntimeException {}
