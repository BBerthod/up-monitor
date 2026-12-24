<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * No recipient of the channel accepted the message, and sending it again would not
 * help: missing setting, blocked address, no subscribed device.
 */
class NotificationNotDeliveredException extends RuntimeException {}
