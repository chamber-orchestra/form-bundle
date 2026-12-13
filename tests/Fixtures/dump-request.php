<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

require dirname(__DIR__, 2).'/vendor/autoload.php';

$request = Symfony\Component\HttpFoundation\Request::createFromGlobals();
header('Content-Type: application/json');
echo json_encode([
    'method' => $request->getMethod(),
    'request' => $request->request->all(),
    'oversized' => new Symfony\Component\Form\Util\ServerParams()->hasPostMaxSizeBeenExceeded(),
    'files' => array_map(static fn ($f) => $f->getClientOriginalName(), $request->files->all()),
], \JSON_THROW_ON_ERROR);
