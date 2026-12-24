<?php

namespace App\Services\DataForSeo;

use RuntimeException;

/** The call would exceed the team's monthly DataForSEO research budget: nothing was sent. */
class DataForSeoBudgetExceeded extends RuntimeException {}
