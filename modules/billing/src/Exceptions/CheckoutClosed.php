<?php

declare(strict_types=1);

namespace Modules\Billing\Exceptions;

use RuntimeException;

/** The provider confirms the session closed without a payment. Never use for transport errors. */
final class CheckoutClosed extends RuntimeException {}
