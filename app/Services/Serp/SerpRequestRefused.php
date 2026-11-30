<?php

namespace App\Services\Serp;

use RuntimeException;

/** The provider refused a request, or it was never sent: nothing can have been billed. */
class SerpRequestRefused extends RuntimeException {}
