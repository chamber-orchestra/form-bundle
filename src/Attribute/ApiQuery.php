<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\FormBundle\Attribute;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Validator\Constraints\GroupSequence;

/** Opt-in query DTO with the same validation response as ApiPayload. */
#[\Attribute(\Attribute::TARGET_PARAMETER)]
final class ApiQuery extends MapQueryString
{
    /**
     * @param array<string,mixed>                    $serializationContext
     * @param list<string>|string|GroupSequence|null $validationGroups
     */
    public function __construct(?string $key = null, array $serializationContext = [], array|string|GroupSequence|null $validationGroups = null)
    {
        parent::__construct(
            serializationContext: [
                AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false,
                AbstractObjectNormalizer::DISABLE_TYPE_ENFORCEMENT => false,
            ] + $serializationContext,
            validationGroups: $validationGroups,
            validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
            key: $key,
        );
    }
}
