<?php

namespace App\Services;

use RuntimeException;

/**
 * Wikipedia or Wikidata could not be asked. This is not the same as a finished search with no match.
 */
class WikimediaLookupException extends RuntimeException
{
}
