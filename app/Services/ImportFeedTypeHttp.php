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

namespace Import\Services;

use Atro\Core\Exceptions\Forbidden;
use Atro\Core\Templates\Services\Subtype;
use Espo\ORM\Entity;
use Import\Services\ImportFeed as ImportFeedService;
use Import\Jobs\ImportTypeHttpJobCreator;

class ImportFeedTypeHttp extends Subtype
{
    public function generateSourceFields(Entity $importFeed): array
    {
        if (!$this->container->get('acl')->check($importFeed, 'edit')) {
            throw new Forbidden();
        }

        $httpUrl = $this->container->get('twig')
            ->renderTemplate((string)$importFeed->getSubtype()->get('httpUrl'), ['total' => 5, 'limit' => 5, 'offset' => 0]);

        $httpBody = $this->container->get('twig')
            ->renderTemplate((string)$importFeed->getSubtype()->get('httpBody'), ['total' => 5, 'limit' => 5, 'offset' => 0]);

        $attachment = $this->container->get(ImportTypeHttpJobCreator::class)
            ->createAttachmentViaHttpRequest($importFeed, $httpUrl, $httpBody);

        $payload = new \stdClass();
        $payload->fileId = $attachment->get('id');
        $payload->format = $importFeed->get('format');
        $payload->delimiter = $importFeed->get('fileFieldDelimiter');
        $payload->enclosure = $importFeed->get('fileTextQualifier');
        $payload->headerRowNumber = $importFeed->get('headerRowNumber');
        $payload->sheet = $importFeed->get('sheet');
        $payload->excludedNodes = $importFeed->get('excludedNodes');
        $payload->keptStringNodes = $importFeed->get('keptStringNodes');

        $sourceFields = $this->getImportFeedService()->getFileColumns($payload);

        return [
            'fileId'       => $attachment->get('id'),
            'fileName'     => $attachment->get('name'),
            'sourceFields' => $sourceFields,
        ];
    }

    public function generateURL(Entity $importFeed): string
    {
        if (!$this->container->get('acl')->check($importFeed, 'edit')) {
            throw new Forbidden();
        }

        $connectionType = $this->container->get(ImportTypeHttpJobCreator::class)
            ->createConnection($importFeed->getSubtype()->get('connectionId'));

        return $connectionType->generateUrlForEntity($importFeed->get('entity'));
    }

    protected function getImportFeedService(): ImportFeedService
    {
        return $this->container->get('serviceFactory')->create('ImportFeed');
    }
}
