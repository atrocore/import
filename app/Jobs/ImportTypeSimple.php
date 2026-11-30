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

namespace Import\Jobs;

use Atro\Core\Exceptions\Error;
use Atro\Core\Exceptions\NotModified;
use Atro\Core\EventManager\Event;
use Atro\Entities\File;
use Atro\Entities\Job;
use Atro\Entities\User;
use Atro\Jobs\AbstractJob;
use Atro\Jobs\JobInterface;
use Atro\Core\EventManager\Manager;
use Atro\Core\Exceptions\BadRequest;
use Atro\Core\Utils\Util;
use Atro\Core\Services\AbstractService;
use Import\Core\Exceptions\MoreThanOneRecordFound;
use Espo\ORM\Entity;
use Import\Entities\ImportFeed;
use Import\Services\ImportFeed as ImportFeedService;
use Import\FieldConverters\Link;
use Import\ProcessingTypes\AbstractProcessingType;
use Import\Core\RecordWriter;
use Atro\Core\Templates\Repositories\Subtype as SubtypeRepository;

class ImportTypeSimple extends AbstractJob implements JobInterface
{
    private const CACHE_DIR = 'data/import-cache';
    public const MEMORY_KEYS = 'loaded_exists_entities_keys';
    public const MEMORY_EMPTY_QUERY_RES = 'queries_with_empty_result';
    public const MEMORY_WHERE_KEYS = 'loaded_exists_entities_by_where_keys';
    private bool $lastIteration = false;
    private ?string $skipValue = null;
    private ?string $markForUnlinkedAttribute = null;

    public function prepareJobData(
        ImportFeed $feed,
        string     $attachmentId,
        ?int       $headerRowNumber = null,
        ?int       $dataStartRowNumber = null
    ): array
    {
        if (empty($attachmentId) || empty($file = $this->getEntityById('File', $attachmentId))) {
            $attachmentId = $feed->get('fileId');
            if (!empty($attachmentId)) {
                $file = $this->getEntityById('File', $attachmentId);
            }
        }

        if (empty($file)) {
            throw new BadRequest($this->translate('noSuchFile', 'exceptions', 'ImportFeed'));
        }

        // a caller can tell us the attachment's own row layout differs from the feed's configured
        // one - e.g. ImportJobCreator hands us a split part file whose header (if any) was already
        // normalized to row 1, regardless of where it sat in the original file
        $headerRowNumber    = $headerRowNumber ?? $feed->getHeaderRowNumber();
        $dataStartRowNumber = $dataStartRowNumber ?? $feed->getDataStartRowNumber();

        $result = [
            "name"               => $feed->get('name'),
            "offset"             => $dataStartRowNumber - 1,
            "limit"              => $this->getConfig()->get('importLimit', 5000),
            "fileFormat"         => $feed->get('format'),
            "delimiter"          => $feed->getDelimiter(),
            "enclosure"          => $feed->getEnclosure(),
            "headerRowNumber"    => $headerRowNumber,
            "dataStartRowNumber" => $dataStartRowNumber,
            "adapter"            => $feed->get('adapter'),
            "action"             => $feed->get('fileDataAction'),
            "attachmentId"       => $attachmentId,
            "importFeedId"       => $feed->get('id'),
            "processingType"     => $feed->get('processingType'),
            "data"               => $feed->getConfiguratorData(),
            "repeatProcessing"   => $feed->get("repeatProcessing"),
            "sheet"              => $feed->get("sheet"),
            "executeAs"          => $feed->get("executeAs"),
            "feedPayload"        => $feed->get('feedPayload'),
        ];

        if (in_array($result['fileFormat'], ['CSV', 'Excel'], true)) {
            $fileParser = $this->getFileParser($result['fileFormat']);
            $fileParser->setData($result);
            $result['sourceFields'] = $fileParser->getFileColumns($file);
        }

        return $this
            ->getEventManager()
            ->dispatch(new Event(['result' => $result, 'importFeed' => $feed, 'attachment' => $file]), 'prepareJobData')
            ->getArgument('result');
    }

    public function createConvertedFileForJob(string $importJobId, ?array $jobData = null): ?string
    {
        $importJob = $this->getEntityManager()->getRepository('ImportJob')->where(['id' => $importJobId])->findOne();
        if (empty($importJob)) {
            throw new BadRequest("ImportJob '$importJobId' does not exist.");
        }

        if (!empty($importJob->get('convertedFileId'))) {
            return $importJob->get('convertedFileId');
        }

        // prepare job data
        if (empty($jobData)) {
            $qmJob = $this->getEntityManager()->getRepository('ImportJob')->getQmJob($importJob);
            if (empty($qmJob)) {
                throw new BadRequest("Job for ImportJob '{$importJob->get('id')}' does not exist.");
            }
            $jobData = json_decode(json_encode($qmJob->get('payload')), true);
        }

        $convertedFile = $this->createConvertedFile($importJob->get('importFeed'), $jobData);

        $importJob->set('convertedFileId', $convertedFile->get('id'));
        $this->getEntityManager()->saveEntity($importJob);

        return $importJob->get('convertedFileId');
    }

    public function createConvertedFile(Entity $importFeed, array $jobData): File
    {
        $this->prepareConfigurator($jobData);

        $idFields = $this->getLinkFields($jobData['data']['entity'], $jobData['data']['idField']);

        $rows                = [];
        $this->lastIteration = false;
        while (($inputData = $this->getInputData($jobData)) !== null) {
            if (empty($inputData)) {
                continue;
            }

            $this->getMemoryStorage()->set('importRowsPart', $inputData);
            // add column converted_{field} to the row
            foreach ($inputData as $i => $row) {
                $this->processConvertedFileRow($jobData, $row, $idFields);
                if ($row === null) {
                    unset($inputData[$i]);
                    continue;
                }
                $inputData[$i] = $row;
            }

            $rows = array_merge($rows, $inputData);
        }

        $inputData               = new \stdClass();
        $inputData->name         = ImportFeedService::generateFileName('converted-' . preg_replace("/[^a-z0-9.!?]/", '', mb_strtolower($importFeed->get('name'))) . '.csv');
        $inputData->importFeedId = $importFeed->get('id');
        $inputData->importJobId  = $jobData['data']['importJobId'];
        $inputData->folderId     = $this->getService('ImportFeed')->createImportFileFolder($importFeed)->get('id');
        $fileParser              = $this->getFileParser('CSV');
        $fileParser->setData($jobData);

        $fileId = $this
            ->getService('File')
            ->createFileViaContents($inputData, $fileParser->createFileContent($rows));

        return $this->getEntityManager()->getEntity('File', $fileId);
    }

    public function run(Job $job): void
    {
        $this->runNow($job->getPayload(), $job);
    }

    public function runNow(array $data, ?Job $job = null): void
    {
        if ($data['processingType'] !== 'configurator') {
            $className = $this->getMetadata()->get("app.processingTypes.{$data['processingType']}.className");
            if (!empty($className) && is_a($className, AbstractProcessingType::class, true)) {
                $this->getContainer()->get($className)->runNow($data, $job);
                return;
            }
        }

        $importFeedId = $data['importFeedId'] ?? null;
        $importJobId  = $data['data']['importJobId'] ?? null;
        $scope        = $data['data']['entity'] ?? null;
        if (empty($importFeedId) || empty($importJobId) || empty($scope)) {
            throw new Error('importFeedId, importJobId or entity is empty');
        }

        $currentUser = $this->getContainer()->get('user');

        $executeAs = $data['executeAs'] ?? 'system';
        if ($executeAs === 'system') {
            $user = $this->getEntityManager()->getRepository('User')->getGlobalSystemUser();
        } else {
            $user = $this->getContainer()->get('user')->getSystemUser();
        }

        $userChanged = $currentUser !== $user;

        if ($userChanged) {
            $this->auth($user);
        }

        if ($this->getMetadata()->get("scopes.$scope.hasAttribute")) {
            $this->getService('ImportFeed')->putAttributesToMetadata($importFeedId);
        }

        if ($this->getMetadata()->get("scopes.$scope.hasSubtypeFields")) {
            $this->getService('ImportFeed')->putSubtypeFieldsToMetadata($importFeedId);
        }

        // prepare file row
        $fileRow = (int)(($data['rowNumberPart'] ?? 0) + ($data['offset'] ?? 1));
        $this->getMemoryStorage()->set('importRowNumber', $fileRow);

        $this->createConvertedFileForJob($importJobId, $data);

        // the converted file is always structured header-then-data (no gap rows), regardless
        // of the original file's headerRowNumber/dataStartRowNumber, so start reading it fresh
        $data['offset'] = 0;

        $importJob = $this->getEntityById('ImportJob', $importJobId);

        $this->getMemoryStorage()->set('importJobId', $importJob->get('id'));
        $this->getMemoryStorage()->set('skipAssignmentNotifications', true);
        $this->getMemoryStorage()->set('skipHooks', true);

        $entityService = $this->getService($scope);

        $this->prepareConfigurator($data);

        $processedIds = [];

        while (!empty($inputData = $this->readConvertedFile($importJob->get('convertedFileId'), $data))) {
            $this->getMemoryStorage()->set('importRowsPart', $inputData);
            while (!empty($inputData)) {
                $row = array_shift($inputData);

                // increase file row number
                $fileRow++;
                $this->getMemoryStorage()->set('importRowNumber', $fileRow);

                // prepare log entity
                $log = $this->getEntityManager()->getEntity('ImportJobLog');
                $log->set([
                    'entityName'  => $scope,
                    'importJobId' => $importJob->get('id'),
                    'row'         => $row,
                    'rowNumber'   => $fileRow
                ]);

                if ($this->skipRow($row, $data)) {
                    $log->set('type', 'skip');
                    $this->getEntityManager()->saveEntity($log);
                    continue;
                }

                try {
                    $where = $this->prepareWhere($entityService->getEntityType(), $data['data'], $row);

                    $id     = null;
                    $entity = $this->findExistEntity($entityService->getEntityType(), $data['data'], $where);
                    if (!empty($entity)) {
                        $id = $entity->get('id');
                        $log->set('entityId', $id);
                    } elseif (!in_array($data['action'], ['update', 'update_delete', 'delete_found', 'delete_not_found'])) {
                        $this->checkRecordOfAnotherSubtype($entityService->getEntityType(), $where);
                    }

                    /**
                     * Check if such row is already processed
                     */
                    if (!empty($id) && in_array($id, $processedIds)) {
                        switch ($data['repeatProcessing']) {
                            case 'repeat':
                                // clear memory
                                $processedIds = [];
                                break;
                            case 'skip':
                                $log->set('type', 'skip');
                                $this->getEntityManager()->saveEntity($log);
                                continue 2;
                                break;
                            default:
                                throw new BadRequest($this->translate('alreadyProceeded', 'exceptions', 'ImportFeed'));
                        }
                    }
                } catch (BadRequest $e) {
                    $log->set('type', 'error');
                    $log->set('message', $e->getMessage());
                    $this->getEntityManager()->saveEntity($log);

                    if ($e instanceof MoreThanOneRecordFound && self::isDeleteAction($data['action'])) {
                        throw new MoreThanOneRecordFound($this->translate('cannotDetermineRecordToDelete', 'exceptions', 'ImportFeed'));
                    }

                    continue;
                } catch (\Throwable $e) {
                    $log->set('type', 'error');
                    $log->set('message', $e->getMessage());
                    $this->getEntityManager()->saveEntity($log);

                    if ($this->getConfig()->get('tracingImportErrors')) {
                        $GLOBALS['log']->error("Import Job '{$importJob->get('id')}' Failed. Message: '{$e->getMessage()}'. Trace: '{$e->getTraceAsString()}'.");
                    }

                    continue;
                }

                if (in_array($data['action'], ['create', 'create_delete']) && !empty($entity)) {
                    $log->set('type', 'skip');
                    $this->getEntityManager()->saveEntity($log);
                    continue 1;
                }

                if (in_array($data['action'], ['delete_found', 'update', 'update_delete']) && empty($entity)) {
                    $log->set('type', 'skip');
                    $this->getEntityManager()->saveEntity($log);
                    continue 1;
                }

                if ($data['action'] == 'delete_not_found') {
                    $log->set('type', 'skip');
                    $this->getEntityManager()->saveEntity($log);
                    continue 1;
                }

                $action = $data['action'];

                if (!$this->getEntityManager()->getPDO()->inTransaction()) {
                    $this->getEntityManager()->getPDO()->beginTransaction();
                }

                try {
                    $input                      = new \stdClass();
                    $input->_importJobData      = $data;
                    $input->_importInputDataRow = $row;

                    $this->getMemoryStorage()->set("import_job_{$importJob->get('id')}_rowNumberPart", $data['rowNumberPart'] ?? 0);

                    foreach ($data['data']['configuration'] as $item) {
                        // skip import item if needed
                        if (isset($item['column']) && is_array($item['column'])) {
                            foreach ($item['column'] as $column) {
                                if (array_key_exists($column, $row) && $row[$column] == $this->skipValue) {
                                    continue 2;
                                }
                                if (!empty($data['data']['skipMissingSourceFields']) && !array_key_exists($column, $row)) {
                                    continue 2;
                                }
                            }
                        }

                        if ($action === 'update' && in_array($item['name'], $data['data']['idField'])) {
                            continue 1;
                        }

                        $type = $this->prepareFieldType($item, $input, $entity ?? null);

                        try {
                            if (!empty($item['entityAttributeId']) && $this->shouldUnlinkAttribute($item, $row)) {
                                if (!property_exists($input, '__attributesToRemove')) {
                                    $input->__attributesToRemove = [];
                                }
                                $input->__attributesToRemove[] = $item['entityAttributeId'];
                            } else {
                                $this->getService('ImportConfiguratorItem')->getFieldConverter($type)->convert($input, $item, $row);
                            }
                            $this->getMemoryStorage()->set("import_job_{$importJob->get('id')}_input", $input);
                        } catch (BadRequest $e) {
                            $message = '';
                            if (array_key_exists('column', $item)) {
                                $message = $this->translate('convertValidationPrefix', 'exceptions', 'ImportFeed');
                                $values  = [];
                                foreach ($item['column'] as $column) {
                                    $values[] = array_key_exists($column, $row) ? $row[$column] : '';
                                }
                                $message = str_replace(['{{value}}', '{{column}}'], [implode(', ', $values), implode(', ', $item['column'])], $message);
                            }
                            throw new BadRequest($message . lcfirst($e->getMessage()));
                        }
                    }

                    if (empty($id)) {
                        if ($action == 'delete_found') {
                            $log->set('type', 'delete');
                        } else {
                            $id = $this->getRecordWriter()->create($entityService->getEntityType(), $input);
                            $log->set('type', 'create');
                            $log->set('entityId', $id);
                            $processedIds[] = $id;
                        }
                    } elseif ($action === 'delete_found') {
                        $entityService->deleteEntity($id);
                        $log->set('type', 'delete');
                        $processedIds[] = $id;
                    } else {
                        $notModified = true;
                        try {
                            $this->getRecordWriter()->update($entityService->getEntityType(), $id, $input);
                            $log->set('type', 'update');
                            $processedIds[] = $id;
                            $notModified    = false;
                        } catch (NotModified $e) {
                        }

                        if ($notModified) {
                            throw new NotModified();
                        }
                    }

                    if ($this->getEntityManager()->getPDO()->inTransaction()) {
                        $this->getEntityManager()->getPDO()->commit();
                    }
                } catch (\Throwable $e) {
                    if ($this->getEntityManager()->getPDO()->inTransaction()) {
                        $this->getEntityManager()->getPDO()->rollBack();
                    }

                    $message = empty($e->getMessage()) ? $this->getCodeMessage($e->getCode()) : $e->getMessage();

                    if (!$e instanceof NotModified) {
                        $log->set('type', 'error');
                        $log->set('message', $message);
                        $this->getEntityManager()->saveEntity($log);
                    } else {
                        $log->set('type', 'skip');
                        $this->getEntityManager()->saveEntity($log);
                    }

                    $this->afterRowProceed($entityService->getEntityType(), $where, $id, $row, $fileRow);
                    continue;
                }

                if (empty($id)) {
                    $log->set('type', 'skip');
                }

                $this->getEntityManager()->saveEntity($log);

                $this->afterRowProceed($entityService->getEntityType(), $where, $id, $row, $fileRow);
            }
            $this->clearMemoryOfLoadedEntities();
        }

        $this->getMemoryStorage()->set('importRowNumber', (int)(($data['rowNumberPart'] ?? 0) + ($data['offset'] ?? 1)));

        $this->getMemoryStorage()->delete('importJobId');
        $this->getMemoryStorage()->delete('skipAssignmentNotifications');
        $this->getMemoryStorage()->delete('skipHooks');
        $this->getMemoryStorage()->delete('importRowNumber');

        if ($userChanged) {
            $this->auth($currentUser);
        }
    }

    protected function auth(User $user): void
    {
        if ($user->isSystemUser()) {
            $user->set('ipAddress', $_SERVER['REMOTE_ADDR'] ?? null);
        }

        $this->getEntityManager()->setUser($user);
        $this->getContainer()->get(\Atro\Core\UserContext::class)->set($user);
    }

    public function afterRowProceed(string $entityType, array $where, ?string $id, ?array $row, ?int $rowNumber): void
    {
        if (!empty($id)) {
            $keys   = $this->getMemoryStorage()->get(self::MEMORY_KEYS) ?? [];
            $key    = $this->createMemoryKey($entityType, $id);
            $keys[] = $key;
            $this->getMemoryStorage()->set(self::MEMORY_KEYS, $keys);

            $whereKeys = $this->getMemoryStorage()->get(self::MEMORY_WHERE_KEYS) ?? [];
            $whereKey  = $this->createWhereKey(array_keys($where), $this->getMemoryStorage()->get($key));
            if (empty($whereKeys[$whereKey]) || !in_array($key, $whereKeys[$whereKey])) {
                $whereKeys[$whereKey][] = $key;
            }
            $this->getMemoryStorage()->set(self::MEMORY_WHERE_KEYS, $whereKeys);
        }

        $this->getEventManager()->dispatch(new Event([
            'importJobId' => $this->getMemoryStorage()->get('importJobId'),
            'entityId'    => $id,
            'entityType'  => $entityType,
            'row'         => $row,
            'rowNumber'   => $rowNumber,

        ]), 'afterProceedImportRow');
    }

    public function loadExistsEntities(string $entityType, array $configuration, array $where): void
    {
        $keys = $this->getMemoryStorage()->get(self::MEMORY_KEYS) ?? [];
        if (!empty($keys)) {
            return;
        }

        $rows = $this->getMemoryStorage()->get('importRowsPart');

        $collectionWhere = [];
        $nullableFields = [];
        foreach ($rows as $row) {
            try {
                $whereRow = $this->prepareWhere($entityType, $configuration, $row);
            } catch (\Throwable $e) {
                continue;
            }
            foreach ($whereRow as $f => $v) {
                if ($v === null) {
                    $nullableFields[$f] = true;
                    continue;
                }
                if (!isset($collectionWhere[$f]) || !in_array($v, $collectionWhere[$f], true)) {
                    $collectionWhere[$f][] = $v;
                }
            }
        }

        if (empty($collectionWhere) && empty($nullableFields)) {
            throw new \Error('Where is empty');
        }

        $queryWhere = [];
        foreach ($collectionWhere as $f => $values) {
            if (isset($nullableFields[$f])) {
                $queryWhere[] = ['OR' => [[$f => $values], [$f => null]]];
            } else {
                $queryWhere[$f] = $values;
            }
        }
        foreach (array_keys($nullableFields) as $f) {
            if (!isset($collectionWhere[$f])) {
                $queryWhere[$f] = null;
            }
        }

        $key = md5($entityType . json_encode($queryWhere));

        $empties = $this->getMemoryStorage()->get(self::MEMORY_EMPTY_QUERY_RES) ?? [];
        if (!empty($empties[$key])) {
            return;
        }

        $existsEntities = $this->getEntityManager()->getRepository($entityType)
            ->where($queryWhere)
            ->find();

        if (empty($existsEntities[0])) {
            $empties[$key] = true;
            $this->getMemoryStorage()->set(self::MEMORY_EMPTY_QUERY_RES, $empties);
            return;
        }

        $whereKeys = $this->getMemoryStorage()->get(self::MEMORY_WHERE_KEYS) ?? [];

        foreach ($existsEntities as $existsEntity) {
            $key = $this->createMemoryKey($existsEntity->getEntityType(), $existsEntity->get('id'));
            $this->getMemoryStorage()->set($key, $existsEntity);
            $keys[] = $key;

            $whereKey = $this->createWhereKey(array_keys($where), $existsEntity);
            if (empty($whereKeys[$whereKey]) || !in_array($key, $whereKeys[$whereKey])) {
                $whereKeys[$whereKey][] = $key;
            }
        }

        $this->getMemoryStorage()->set(self::MEMORY_KEYS, $keys);
        $this->getMemoryStorage()->set(self::MEMORY_WHERE_KEYS, $whereKeys);
    }

    public function createWhereKey(array $fields, Entity $entity): string
    {
        sort($fields);

        $whereKey = [];
        foreach ($fields as $field) {
            $whereKey[$field] = $entity->get($field);
        }

        return json_encode($whereKey);
    }

    public function clearMemoryOfLoadedEntities(): void
    {
        foreach ($this->getMemoryStorage()->get(self::MEMORY_KEYS) ?? [] as $key) {
            $this->getMemoryStorage()->delete($key);
        }
        $this->getMemoryStorage()->delete(self::MEMORY_KEYS);
        $this->getMemoryStorage()->delete(self::MEMORY_WHERE_KEYS);

        foreach ($this->getMemoryStorage()->get(Link::MEMORY_FOREIGN_KEYS) ?? [] as $entities) {
            foreach ($entities as $keys) {
                foreach ($keys as $key) {
                    $this->getMemoryStorage()->delete($key);
                }
            }
        }
        $this->getMemoryStorage()->delete(Link::MEMORY_FOREIGN_KEYS);
        $this->getMemoryStorage()->delete(Link::MEMORY_WHERE_FOREIGN_KEYS);

        foreach ($this->getMemoryStorage()->get(self::MEMORY_EMPTY_QUERY_RES) ?? [] as $key => $val) {
            $this->getMemoryStorage()->delete($key);
        }
        $this->getMemoryStorage()->delete(self::MEMORY_EMPTY_QUERY_RES);
    }

    public function createMemoryKey(string $entityType, string $entityId): string
    {
        return $this->getEntityManager()->getRepository($entityType)->getCacheKey($entityId);
    }

    public static function isDeleteAction(string $action): bool
    {
        return in_array($action, ['delete_not_found', 'create_delete', 'update_delete', 'create_update_delete']);
    }

    public function readConvertedFile(string $convertedFileId, array &$data): array
    {
        $fileParser = $this->getFileParser('CSV');
        $fileParser->setData($data);

        // the converted file always has a header (its rows are always field-keyed), regardless of
        // the original file's headerRowNumber, so it only needs stripping on the first read
        $includedHeaderRow = $data['offset'] === 0;

        /** @var \Atro\Entities\File $file */
        $file = $this->getEntityById('File', $convertedFileId);

        if (!preg_match('//u', $file->getContents())) {
            throw new BadRequest($this->translate('utf8Expected', 'exceptions', 'ImportFeed'));
        }

        $fileData = $fileParser->getFileData($file, $data['offset'], $data['limit']);
        if (empty($fileData)) {
            return [];
        }

        $data['offset'] = $data['offset'] + $data['limit'];

        if ($includedHeaderRow) {
            // sourceFields is only derivable while $fileData[0] is still the header row; on later
            // batches it's an ordinary data row, so sourceFields is reused as-is instead
            $fileParser->setData(array_merge($data, ['fileData' => $fileData, 'headerRowNumber' => 1]));
            $data['sourceFields'] = $fileParser->getFileColumns($file);

            array_shift($fileData);
        }

        $newFileData = [];
        foreach ($fileData as $line => $fileLine) {
            foreach ($fileLine as $k => $v) {
                $newFileData[$line][$data['sourceFields'][$k]] = $v;
            }
        }

        return $newFileData;
    }

    public function getInputData(array &$data): ?array
    {
        if ($this->lastIteration) {
            return null;
        }

        /** @var \Atro\Entities\File $attachment */
        $attachment = $this->getEntityById('File', $data['attachmentId']);

        $fileParser = $this->getFileParser($data['fileFormat']);
        $fileParser->setData($data);

        $rowNumber = $this->getMemoryStorage()->get('importRowNumber') ?? (($data['rowNumberPart'] ?? 0) + ($data['offset'] ?? 1) + 1);

        switch ($data['fileFormat']) {
            case 'CSV':
            case 'Excel':
                $fileData       = $fileParser->getFileData($attachment, $data['offset'], $data['limit']);
                $data['offset'] = $data['offset'] + $data['limit'];
                if ($fileData === null) {
                    $this->lastIteration = true;
                }

                break;
            case 'JSON':
            case 'XML':
                $fileData            = $fileParser->getFileData($attachment);
                $this->lastIteration = true;
                break;
        }

        if (empty($fileData)) {
            return [];
        }

        /**
         * Prepare table data
         */
        if (in_array($data['fileFormat'], ['CSV', 'Excel'])) {
            if (empty($data['sourceFields'])) {
                // resolve columns from the header row directly, independent of this batch's
                // own read position (the header may not be adjacent to the data range at all)
                $fileParser->setData($data);
                $data['sourceFields'] = $fileParser->getFileColumns($attachment);
            }

            $newFileData = [];
            foreach ($fileData as $line => $fileLine) {
                foreach ($fileLine as $k => $v) {
                    $newFileData[$line][$data['sourceFields'][$k]] = $v;
                }
            }
            $fileData = $newFileData;
            unset($newFileData);
        }

        /**
         * Prepare import rows
         */
        $prepared     = [];
        $originalRows = $fileData;
        while (count($fileData) > 0) {
            $this->getMemoryStorage()->set('importRowNumber', ++$rowNumber);
            $row   = array_shift($fileData);
            $event = $this->getEventManager()->dispatch(new Event(['originalRows' => $originalRows, 'row' => $row, 'jobData' => $data, 'skip' => false]), 'prepareImportRow');
            if (!empty($event->getArgument('skip'))) {
                if (!empty($data['data']['importJobId']) && !empty($data['data']['entity'])) {
                    $log = $this->getEntityManager()->getEntity('ImportJobLog');
                    $log->set([
                        'entityName'      => $data['data']['entity'],
                        'importJobId'     => $data['data']['importJobId'],
                        'rowNumber'       => $rowNumber,
                        'row'             => $row,
                        'type'            => 'skip',
                        'skippedByScript' => true,
                        'message'         => $event->getArgument('skipReason') ?? null
                    ]);
                    $this->getEntityManager()->saveEntity($log);
                }
                continue;
            }
            $prepared[] = $event->getArgument('row');
        }

        $this->getEventManager()->dispatch(new Event(['jobData' => $data]), 'afterPrepareImportRows');

        /**
         * Validation
         */
        if (!empty($prepared)) {
            $missingColumns = [];
            foreach ($data['data']['configuration'] as $item) {
                if (empty($item['column']) || !is_array($item['column'])) {
                    continue 1;
                }
                if (!empty($data['data']['skipMissingSourceFields']) && !in_array($item['name'], $data['data']['idField'])) {
                    continue 1;
                }
                foreach ($item['column'] as $column) {
                    if (!array_key_exists($column, $prepared[0])) {
                        $missingColumns[] = $column;
                    }
                }
            }

            if (!empty($missingColumns)) {
                throw new BadRequest(sprintf($this->translate('missingSourceFields', 'exceptions', 'ImportFeed'), "'" . implode("', '", array_unique($missingColumns)) . "'"));
            }
        }

        return $prepared;
    }

    protected function prepareWhere(string $entityType, array $configuration, array $row): array
    {
        $where = [];
        foreach ($configuration['configuration'] as $k => $item) {
            if (in_array($item['name'], $configuration['idField'])) {
                $type = $this->getMetadata()->get(['entityDefs', $entityType, 'fields', $item['name'], 'type'], 'varchar');
                $this
                    ->getService('ImportConfiguratorItem')
                    ->getFieldConverter($type)
                    ->prepareFindExistEntityWhere($where, $item, $row);
            }
        }

        return $where;
    }

    protected function findExistEntity(string $entityType, array $configuration, array $where): ?Entity
    {
        if (empty($where)) {
            return null;
        }

        $this->loadExistsEntities($entityType, $configuration, $where);

        $whereKeys = $this->getMemoryStorage()->get(self::MEMORY_WHERE_KEYS) ?? [];

        ksort($where);
        $jsonWhere = json_encode($where);

        if (isset($whereKeys[$jsonWhere])) {
            if (isset($whereKeys[$jsonWhere][1])) {
                $fields = [];
                foreach ($configuration['configuration'] as $item) {
                    if (in_array($item['name'], $configuration['idField'])) {
                        $fields[] = $this->translate($item['name'], 'fields', $entityType);
                    }
                }

                throw new MoreThanOneRecordFound(sprintf($this->translate('moreThanOneFound', 'exceptions', 'ImportFeed'), implode(', ', $fields)));
            }

            return $this->getMemoryStorage()->get($whereKeys[$jsonWhere][0]);
        }

        return null;
    }

    /**
     * A record of a subtype is a record of its supertype, so the identifier of a new record can be taken by a record
     * of another subtype.
     */
    protected function checkRecordOfAnotherSubtype(string $entityName, array $where): void
    {
        if (empty($where)) {
            return;
        }

        $repository = $this->getEntityManager()->getRepository($entityName);
        if (!$repository instanceof SubtypeRepository) {
            return;
        }

        $supertypeName = $repository->getSupertypeName();
        $supertypeRepository = $this->getEntityManager()->getRepository($supertypeName);

        // the identifier has to be a field of the supertype
        $seed = $supertypeRepository->get();
        foreach (array_keys($where) as $attribute) {
            if (!$seed->hasAttribute($attribute)) {
                return;
            }
        }

        $record = $supertypeRepository->where($where)->findOne();
        if (empty($record)) {
            return;
        }

        $type = $this->getLanguage()->translateOption((string)$record->get('type'), 'type', $supertypeName);

        throw new BadRequest(sprintf($this->translate('recordExistsWithType', 'exceptions', 'ImportFeed'), $type));
    }

    protected function getCodeMessage(int $code): string
    {
        if ($code == 304) {
            return $this->translate('nothingToUpdate', 'exceptions', 'ImportFeed');
        }

        if ($code == 403) {
            return $this->translate('permissionDenied', 'exceptions', 'ImportFeed');
        }

        return 'HTTP Code: ' . $code;
    }

    public function getCommonFieldsList(): array
    {
        return [
            'delimiter',
            'emptyValue',
            'nullValue',
            'decimalMark',
            'thousandSeparator',
            'markForNoRelation',
            'markForUnlinkedAttribute',
            'fieldDelimiterForRelation',
            'skipValue'
        ];
    }

    public function generateDeleteFilesForJob(Entity $importJob): array
    {
        $result = [];

        /** @var \Import\Repositories\ImportJobLog $repository */
        $repository = $this->getEntityManager()->getRepository('ImportJobLog');
        /** @var \Import\Entities\ImportFeed $importFeed */
        $importFeed = $importJob->get('importFeed');

        $folder = $this->getService('ImportFeed')->createImportFileFolder($importFeed);
        if (!is_dir(self::CACHE_DIR) && !mkdir(self::CACHE_DIR)) {
            throw new Error($this->translate('cacheWriteFailed', 'exceptions', 'ImportJob'));
        }

        $offset = 0;
        $limit  = (int)$importFeed->get('maxPerJob') ?: 60000;
        while (true) {
            $ids = $repository->getNotFoundEntityIdsByJobId($importJob->get('id'), $importJob->get('entityName'), $limit, $offset);
            if (empty($ids)) {
                break;
            }

            $name     = Util::generateUniqueHash() . '.csv';
            $filePath = self::CACHE_DIR . DIRECTORY_SEPARATOR . $name;
            $resource = fopen($filePath, 'w+');
            if ($resource === false) {
                throw new Error($this->translate('cacheWriteFailed', 'exceptions', 'ImportJob'));
            }

            fputcsv($resource, ['id'], $importFeed->getDelimiter(), $importFeed->getEnclosure());

            foreach ($ids as $id) {
                fputcsv($resource, [$id], $importFeed->getDelimiter(), $importFeed->getEnclosure());
            }

            fclose($resource);

            $input               = new \stdClass();
            $input->name         = ImportFeedService::generateFileName($name);
            $input->mimeType     = 'text/csv';
            $input->importFeedId = $importFeed->get('id');
            $input->folderId     = $folder->get('id');
            $result[]            = $this->getService('File')->moveLocalFileToFileEntity($input, $filePath);

            $offset += $limit;
        }

        return $result;
    }

    public static function clearCache(): void
    {
        Util::removeDir(self::CACHE_DIR);
    }

    public function prepareConfigurator(array &$data): void
    {
        if (empty($data['data']['entity']) || empty($data['data']['configuration'])) {
            return;
        }

        $scope     = $data['data']['entity'];
        $fieldDefs = $this->getMetadata()->get(['entityDefs', $scope, 'fields']) ?? [];

        foreach ($data['data']['configuration'] as $k => $v) {
            // set position
            $data['data']['configuration'][$k]['pos'] = $k;

            // update name for attributes fields
            if ($this->getMetadata()->get("scopes.$scope.hasAttribute")) {
                if (!empty($v['entityAttributeId']) && (empty($v['name']) || !array_key_exists($v['name'], $fieldDefs))) {
                    foreach ($fieldDefs as $field => $def) {
                        if (!empty($def['attributeId']) && $def['attributeId'] === $v['entityAttributeId']) {
                            $data['data']['configuration'][$k]['name'] = $field;
                            break;
                        }
                    }
                }
            }

            // set skip value
            $this->skipValue                = array_key_exists('skipValue', $v) ? $v['skipValue'] : 'Skip';
            $this->markForUnlinkedAttribute = array_key_exists('markForUnlinkedAttribute', $v) ? $v['markForUnlinkedAttribute'] : 'N/A';
        }
    }

    protected function getService(string $name): AbstractService
    {
        $key = "service_{$name}";

        if (!$this->getMemoryStorage()->has($key)) {
            $this->getMemoryStorage()->set($key, $this->getContainer()->get('serviceFactory')->create($name));
        }

        return $this->getMemoryStorage()->get($key);
    }

    protected function getRecordWriter(): RecordWriter
    {
        return $this->getContainer()->get(RecordWriter::class);
    }

    protected function getEventManager(): Manager
    {
        return $this->getContainer()->get('eventManager');
    }

    protected function getFileParser(string $format): \Import\FileParsers\FileParserInterface
    {
        return $this->getContainer()->get(ImportFeed::getFileParserClass($format));
    }

    public function getEntityById(string $scope, string $id): Entity
    {
        $entity = $this->getEntityManager()->getEntity($scope, $id);
        if (empty($entity)) {
            throw new BadRequest("No such $scope '$id'.");
        }

        return $entity;
    }

    protected function prepareFieldType(array $item, \stdClass $input, ?Entity $entity): string
    {
        $fieldName = $item['name'];
        $type      = $this->getMetadata()->get(['entityDefs', $item['entity'], 'fields', $fieldName, 'type'], 'varchar');

        if ($type === "link" && !empty($this->getMetadata()->get(['entityDefs', $item['entity'], 'fields', $fieldName, 'unitIdField']))) {
            $type = 'unit';
        }

        if ($type === "varchar" && !empty($this->getMetadata()->get(['entityDefs', $item['entity'], 'fields', $fieldName, 'combinedField']))) {
            $type = 'valueWithUnit';
        }

        return $type;
    }

    protected function skipRow(array $row, array $data): bool
    {
        if (empty($data['data']['entity'])) {
            return true;
        }

        if (empty($data['data']['configuration'][0])) {
            return true;
        }

        return false;
    }

    public function getLinkFields(string $scope, array $fields): array
    {
        $linkFields = [];
        foreach ($fields as $field) {
            $type = $this->getMetadata()->get(['entityDefs', $scope, 'fields', $field, 'type']);
            if (in_array($type, ['link', 'linkMultiple'])) {
                $value = $field;
                if ($type == 'link') {
                    $value .= 'Id';
                } else if ($type == 'linkMultiple') {
                    $value .= 'Ids';
                }

                $linkFields[$field] = $value;
            }
        }

        return $linkFields;
    }

    public function processConvertedFileRow(array $jobData, array &$row, array $idFields): void
    {
        try {
            $where = $this->prepareWhere($jobData['data']['entity'], $jobData['data'], $row);
            foreach ($where as $key => $value) {
                if (is_array($value)) {
                    $value = implode($jobData['data']['delimiter'], $value);
                }

                if (in_array($key, $idFields)) {
                    $row["converted_$key"] = $value;
                }
            }
        } catch (\Throwable $e) {
            // skip empty rows on import
            if ($this->getMemoryStorage()->get('importJobId')) {
                $row = null;
            } else {
                foreach ($idFields as $field => $value) {
                    $row["converted_$value"] = null;
                }
            }

            return;
        }

    }

    public function shouldUnlinkAttribute(array $item, array $row): bool
    {
        if (isset($item['column']) && is_array($item['column'])) {
            foreach ($item['column'] as $column) {
                if (array_key_exists($column, $row) && $row[$column] == $this->markForUnlinkedAttribute) {
                    return true;
                }
            }
        }
        return false;
    }
}
