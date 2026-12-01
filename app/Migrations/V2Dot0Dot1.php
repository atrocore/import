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
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Schema\Schema;

class V2Dot0Dot1 extends Base
{
    /**
     * The scheduled job types of the module and the action types that replace them: the type of the action, its unique
     * key and the columns of its subtype table filled from the columns of the scheduled job.
     */
    protected const TYPES = [
        'ImportFeed' => ['type' => 'import', 'uniqueKey' => null, 'columns' => ['import_feed_id' => 'import_feed_id']],
    ];

    /**
     * The tables of the new action subtypes with their link columns.
     */
    protected const NEW_SUBTYPES = [];

    public function getMigrationDateTime(): ?\DateTime
    {
        return new \DateTime('2026-12-01 20:00:00');
    }

    /**
     * A scheduled job always executes an action: every scheduled job of an import feed is replaced by an action of the type "import".
     */
    public function up(): void
    {
        $fromSchema = $this->getCurrentSchema();
        $toSchema = clone $fromSchema;

        foreach (self::NEW_SUBTYPES as $type => $linkColumns) {
            $this->createSubtypeTable($toSchema, $type, $linkColumns);
        }

        foreach ($this->schemasDiffToSql($fromSchema, $toSchema) as $sql) {
            $this->getDbal()->executeStatement($sql);
        }

        if (!$fromSchema->hasTable('scheduled_job') || !$fromSchema->hasTable('action')) {
            return;
        }

        $scheduledJobs = $this->getDbal()->createQueryBuilder()
            ->select('*')
            ->from('scheduled_job')
            ->where('deleted = :false')
            ->andWhere('type IN (:types)')
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->setParameter('types', array_keys(self::TYPES), Connection::PARAM_STR_ARRAY)
            ->fetchAllAssociative();

        foreach ($scheduledJobs as $scheduledJob) {
            $data = self::TYPES[$scheduledJob['type']];

            $actionId = $this->findActionByUniqueKey($data['uniqueKey']);
            if ($actionId === null) {
                $actionId = $this->createAction($scheduledJob, $data);
            }

            $this->getDbal()->createQueryBuilder()
                ->update('scheduled_job')
                ->set('action_id', ':actionId')
                ->set('type', ':type')
                ->where('id = :id')
                ->setParameter('actionId', $actionId)
                ->setParameter('type', 'Action')
                ->setParameter('id', $scheduledJob['id'])
                ->executeStatement();
        }
    }

    protected function findActionByUniqueKey(?string $uniqueKey): ?string
    {
        if ($uniqueKey === null) {
            return null;
        }

        $id = $this->getDbal()->createQueryBuilder()
            ->select('id')
            ->from($this->getDbal()->quoteIdentifier('action'))
            ->where('unique_key = :uniqueKey')
            ->andWhere('deleted = :false')
            ->setParameter('uniqueKey', $uniqueKey)
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->fetchOne();

        return $id === false ? null : (string)$id;
    }

    protected function createAction(array $scheduledJob, array $data): string
    {
        $id = $this->generateId();
        $now = (new \DateTime())->format('Y-m-d H:i:s');

        $this->getDbal()->createQueryBuilder()
            ->insert($this->getDbal()->quoteIdentifier('action'))
            ->values([
                'id'          => ':id',
                'name'        => ':name',
                'type'        => ':type',
                'execute_as'  => ':executeAs',
                'is_active'   => ':true',
                'unique_key'  => ':uniqueKey',
                'deleted'     => ':false',
                'created_at'  => ':now',
                'modified_at' => ':now',
            ])
            ->setParameter('id', $id)
            ->setParameter('name', $scheduledJob['name'] ?? $data['type'])
            ->setParameter('type', $data['type'])
            ->setParameter('executeAs', 'system')
            ->setParameter('true', true, ParameterType::BOOLEAN)
            ->setParameter('uniqueKey', $data['uniqueKey'])
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->setParameter('now', $now)
            ->executeStatement();

        $qb = $this->getDbal()->createQueryBuilder()
            ->insert($this->getSubtypeTableName($data['type']))
            ->setValue('id', ':id')
            ->setParameter('id', $id);

        foreach ($data['columns'] as $column => $scheduledJobColumn) {
            $value = $scheduledJob[$scheduledJobColumn] ?? null;
            if ($value === null) {
                continue;
            }

            $qb->setValue($this->getDbal()->quoteIdentifier($column), ":$column");
            $qb->setParameter($column, $value, is_bool($value) ? ParameterType::BOOLEAN : ParameterType::STRING);
        }

        $qb->executeStatement();

        return $id;
    }

    protected function createSubtypeTable(Schema $schema, string $type, array $linkColumns): void
    {
        $tableName = $this->getSubtypeTableName($type);
        if ($schema->hasTable($tableName)) {
            return;
        }

        $table = $schema->createTable($tableName);
        $table->addColumn('id', 'string', ['length' => 36, 'notnull' => true]);
        foreach ($linkColumns as $column) {
            $table->addColumn($column, 'string', ['length' => 36, 'notnull' => false]);
            $table->addIndex([$column], $this->generateName('IDX_', $tableName . '_' . $column));
        }

        $table->setPrimaryKey(['id']);
        $table->addForeignKeyConstraint('action', ['id'], ['id'], ['onDelete' => 'CASCADE'], $this->generateName('FK_', $tableName . '_id'));
    }

    protected function getSubtypeTableName(string $type): string
    {
        return 'action_type_' . strtolower(preg_replace('/([A-Z])/', '_$1', $type));
    }

    protected function generateName(string $prefix, string $name): string
    {
        if (strlen($name) > 55) {
            $name = md5($name);
        }

        return $prefix . strtoupper($name);
    }

    /**
     * A time-ordered UUID (version 7).
     */
    protected function generateId(): string
    {
        $bytes = random_bytes(16);

        $time = (int)floor(microtime(true) * 1000);
        for ($i = 5; $i >= 0; $i--) {
            $bytes[$i] = chr($time & 0xff);
            $time >>= 8;
        }

        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x70);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        $hex = bin2hex($bytes);

        return sprintf('%s-%s-%s-%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20, 12));
    }
}
