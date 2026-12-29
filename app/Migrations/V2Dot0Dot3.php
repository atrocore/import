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

namespace Import\Migrations;

use Atro\Core\Migration\Base;
use Doctrine\DBAL\ParameterType;

class V2Dot0Dot3 extends Base
{
    public function getMigrationDateTime(): ?\DateTime
    {
        return new \DateTime('2026-12-29 12:00:00');
    }

    public function up(): void
    {
        $conn = $this->getDbal();
        $schemaManager = $conn->createSchemaManager();

        if (!$schemaManager->tablesExist(['import_feed', 'import_configurator_item'])) {
            return;
        }

        $feeds = $conn->createQueryBuilder()
            ->select('id', 'entity')
            ->from('import_feed')
            ->where('deleted = :false')
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->fetchAllAssociative();

        $singleParent = [];
        foreach ($feeds as $feed) {
            $entityName = (string)$feed['entity'];
            if (!isset($singleParent[$entityName])) {
                $tableName = strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $entityName));
                $singleParent[$entityName] = $schemaManager->tablesExist([$tableName])
                    && !$schemaManager->tablesExist(["{$tableName}_hierarchy"])
                    && isset($schemaManager->listTableColumns($tableName)['parent_id']);
            }

            if ($singleParent[$entityName]) {
                $this->migrateItems($feed['id']);
            }
        }
    }

    private function migrateItems(string $feedId): void
    {
        $conn = $this->getDbal();

        $names = $conn->createQueryBuilder()
            ->select('name')
            ->from('import_configurator_item')
            ->where('import_feed_id = :feedId')
            ->andWhere('deleted = :false')
            ->setParameter('feedId', $feedId)
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->fetchFirstColumn();

        if (!in_array('parents', $names, true) || in_array('parent', $names, true)) {
            return;
        }

        $items = $conn->createQueryBuilder()
            ->select('id', $conn->quoteIdentifier('default'))
            ->from('import_configurator_item')
            ->where('import_feed_id = :feedId')
            ->andWhere('name = :name')
            ->andWhere('deleted = :false')
            ->setParameter('feedId', $feedId)
            ->setParameter('name', 'parents')
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->fetchAllAssociative();

        foreach ($items as $item) {
            $default = null;
            if (!empty($item['default'])) {
                $ids = json_decode($item['default'], true);
                $default = is_array($ids) ? (reset($ids) ?: null) : $item['default'];
            }

            $conn->createQueryBuilder()
                ->update('import_configurator_item')
                ->set('name', ':name')
                ->set($conn->quoteIdentifier('default'), ':default')
                ->set('replace_array', ':false')
                ->where('id = :id')
                ->setParameter('name', 'parent')
                ->setParameter('default', $default)
                ->setParameter('false', false, ParameterType::BOOLEAN)
                ->setParameter('id', $item['id'])
                ->executeStatement();
        }
    }
}
