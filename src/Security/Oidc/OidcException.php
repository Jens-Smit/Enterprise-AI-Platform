<?php

declare(strict_types=1);

namespace App\Security\Oidc;

/**
 * User-facing OIDC failure: message is shown on the login page and never contains
 * transport details, secrets or tokens.
 */
final class OidcException extends \RuntimeException
{
}
