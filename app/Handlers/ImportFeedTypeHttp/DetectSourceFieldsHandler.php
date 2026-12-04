<?php
/**
 * AtroCore Software
 *
 * This source file is available under GNU General Public License version 3 (GPLv3).
 * Full copyright and license information is available in LICENSE.txt, located in the root directory.
 *
 * @copyright  Copyright (c) AtroCore GmbH (https://www.atrocore.com)
 * @license    GPLv3 (https://www.gnu.org/licenses/)
 */

declare(strict_types=1);

namespace Import\Handlers\ImportFeedTypeHttp;

use Atro\Core\Exceptions\NotFound;
use Atro\Core\Http\Response\JsonResponse;
use Atro\Core\Routing\Route;
use Atro\Handlers\AbstractHandler;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(
    path: '/ImportFeedTypeHttp/{id}/detectSourceFields',
    methods: [
        'POST',
    ],
    summary: 'Detect source fields',
    description: 'Fetches a sample response from the configured HTTP source and returns the detected source fields for use in import feed column mapping.',
    tag: 'ImportFeedTypeHttp',
    operationId: 'detectHttpImportSourceFields',
    parameters: [
        [
            'name'        => 'id',
            'in'          => 'path',
            'required'    => true,
            'description' => 'ID of the ImportFeed record.',
            'schema'      => [
                'type' => 'string',
            ],
        ],
    ],
    responses: [
        200 => [
            'description' => 'Detected source fields and the temporary file created from the HTTP response',
            'content'     => [
                'application/json' => [
                    'schema' => [
                        'type'       => 'object',
                        'properties' => [
                            'fileId'       => [
                                'type'        => 'string',
                                'description' => 'ID of the file created from the HTTP response.',
                            ],
                            'fileName'     => [
                                'type'        => 'string',
                                'description' => 'Name of the file created from the HTTP response.',
                            ],
                            'sourceFields' => [
                                'type'        => 'array',
                                'description' => 'Names of the source fields detected in the HTTP response.',
                                'items'       => [
                                    'type' => 'string',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
        403 => [
            'description' => 'Access denied',
        ],
        404 => [
            'description' => 'Import feed not found',
        ],
    ],
    entities: [
        'ImportFeed',
    ],
)]
class DetectSourceFieldsHandler extends AbstractHandler
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $importFeed = $this->getEntityManager()->getEntity('ImportFeed', $request->getAttribute('id'));
        if (empty($importFeed)) {
            throw new NotFound();
        }

        return new JsonResponse($this->getRecordService('ImportFeedTypeHttp')->generateSourceFields($importFeed));
    }
}
