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

namespace Import\Repositories;

use Atro\Core\Exceptions\BadRequest;
use Atro\Core\Templates\Repositories\Base;
use Doctrine\DBAL\ParameterType;
use Espo\ORM\Entity;

class ImportConfiguratorItem extends Base
{
    public static function prepareConverterType(string $type): string
    {
        if ($type === 'rangeInt') {
            return 'int';
        }

        if ($type === 'rangeFloat') {
            return 'float';
        }

        return $type;
    }

    /**
     * The names of the fields imported by the configurator items of the import feed.
     */
    public function getNames(string $importFeedId): array
    {
        return $this->getDbal()->createQueryBuilder()
            ->select('DISTINCT name')
            ->from('import_configurator_item')
            ->where('import_feed_id = :importFeedId')
            ->andWhere('deleted = :false')
            ->setParameter('importFeedId', $importFeedId)
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->fetchFirstColumn();
    }

    protected function beforeSave(Entity $entity, array $options = [])
    {
        if (empty($importFeed = $entity->get('importFeed'))) {
            throw new BadRequest('ImportFeed is required for Configurator item.');
        }

        $isSubtypeField = $this
            ->container
            ->get('serviceFactory')
            ->create('ImportFeed')
            ->putSubtypeFieldToMetadata((string)$importFeed->get('entity'), (string)$entity->get('name'));

        // a record is found by the fields of the supertype only
        if ($isSubtypeField && !empty($entity->get('entityIdentifier'))) {
            throw new BadRequest($this->container->get('language')->translate('subtypeFieldCannotBeIdentifier', 'exceptions', 'ImportConfiguratorItem'));
        }

        $this->checkIfVirtualFieldIsIdentifier($entity, $importFeed);

        // an identifier is used to find the related record, it cannot be created at the same time
        if (!empty($entity->get('entityIdentifier'))) {
            $entity->set('createIfNotExist', false);
        }

        $type = $this->getMetadata()->get(['entityDefs', $importFeed->get('entity'), 'fields', $entity->get('name'), 'type'], 'varchar');
        if ($type === 'varchar' && !empty($this->getMetadata()->get(['entityDefs', $importFeed->get('entity'), 'fields', $entity->get('name'), 'combinedField']))) {
            $type = 'valueWithUnit';
        }

        $this->prepareDefaultField($type, $entity);

        if (!empty($entity->get('createIfNotExist'))) {
            $columns  = $entity->get('foreignColumn');
            $importBy = $entity->get('foreignImportBy');

            if (empty($columns) || empty($importBy)) {
                throw new BadRequest($this->container->get('language')->translate('foreignColumnsAndFieldsEmpty', 'exceptions', 'ImportConfiguratorItem'));
            }

            if ((count($columns) === 1 && count($importBy) < 1) || (count($columns) > 1 && count($columns) !== count($importBy))) {
                throw new BadRequest($this->container->get('language')->translate('wrongFieldsNumber', 'exceptions', 'ImportConfiguratorItem'));
            }
        }

        if ($entity->isNew()) {
            $last = $this
                ->where(['importFeedId' => $entity->get('importFeedId')])
                ->order('sortOrder', 'DESC')
                ->findOne();

            if (is_null($entity->get('sortOrder'))) {
                $entity->set('sortOrder', empty($last) ? 0 : (int)$last->get('sortOrder') + 1);
            }
        }

        parent::beforeSave($entity, $options);
    }

    public function checkIfVirtualFieldIsIdentifier(Entity $entity, Entity $importFeedEntity): void
    {
        $configuratorFieldName = $entity->get('name');
        $isIdentifier          = $entity->get('entityIdentifier');

        if (!empty($configuratorFieldName)) {
            $fieldDefs = $this->getMetadata()
                ->get(['entityDefs', $importFeedEntity->get('entity'), 'fields', $configuratorFieldName], []);

            $isVirtualField = !empty($fieldDefs['notStorable']);

            if ($isIdentifier === true && $isVirtualField === true) {
                $isParentField = $configuratorFieldName === 'parent' && $this->getMetadata()->get(['scopes', $importFeedEntity->get('entity'), 'type']) === 'Hierarchy';

                // allow parent field only for hierarchy
                if (!$isParentField) {
                    throw new BadRequest('Virtual field should not be set as identifier');
                }
            }
        }
    }

    protected function prepareDefaultField(string $type, Entity $entity): void
    {
        $this
            ->container
            ->get('serviceFactory')
            ->create('ImportConfiguratorItem')
            ->getFieldConverter($type)
            ->prepareForSaveConfiguratorDefaultField($entity);
    }
}
