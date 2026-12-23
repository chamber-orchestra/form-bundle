<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\FormBundle\Attribute;

use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Validator\Constraints\GroupSequence;

/** Opt-in JSON object input. Leave multipart and partial-update semantics to Symfony Form. */
#[\Attribute(\Attribute::TARGET_PARAMETER)]
final class ApiPayload extends MapRequestPayload
{
    /**
     * @param array<string,mixed>                    $serializationContext
     * @param list<string>|string|GroupSequence|null $validationGroups
     */
    public function __construct(array $serializationContext = [], array|string|GroupSequence|null $validationGroups = null)
    {
        parent::__construct(
            acceptFormat: 'json',
            serializationContext: [
                AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false,
                AbstractObjectNormalizer::DISABLE_TYPE_ENFORCEMENT => false,
            ] + $serializationContext,
            validationGroups: $validationGroups,
        );
    }
}
