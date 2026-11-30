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

namespace Import\Core;

use Atro\Core\Container;
use Atro\Core\Exceptions\BadRequest;

/**
 * Creates and updates the imported records. A record of an entity with subtypes is written via its subtype record:
 * the subtype is defined by the type given for the record, which is required and cannot be changed. The fields of the
 * subtypes are given named "<Subtype>_<field>": the ones of the subtype of the record are written, the others are not.
 */
class RecordWriter
{
    private array $services = [];

    public function __construct(private readonly Container $container)
    {
    }

    public function create(string $entityName, \stdClass $input): string
    {
        if (!$this->hasSubtypes($entityName)) {
            return $this->getService($entityName)->createEntity($input);
        }

        $type = $this->getType($input);
        $subtype = $entityName . 'Type' . ucfirst($type);
        if ($this->container->get('metadata')->get(['scopes', $subtype, 'type']) !== 'Subtype') {
            throw new BadRequest(sprintf($this->translate('noSuchType'), $type));
        }

        // a subtype record has the id of the record
        return (string)$this->getService($subtype)->createEntity($this->prepareSubtypeInput($entityName, $subtype, $input));
    }

    public function update(string $entityName, string $id, \stdClass $input): bool
    {
        if (!$this->hasSubtypes($entityName)) {
            return $this->getService($entityName)->updateEntity($id, $input);
        }

        $type = $this->getType($input);

        $record = $this->container->get('entityManager')->getRepository($entityName)->get($id);
        if (!empty($record) && $type !== (string)$record->get('type')) {
            throw new BadRequest($this->translate('typeCannotBeChanged'));
        }

        // a record of the type of a module that is not installed has no subtype record
        $subtypeRecord = $record?->getSubtype();
        if (empty($subtypeRecord)) {
            return $this->getService($entityName)->updateEntity($id, $this->prepareSubtypeInput($entityName, null, $input));
        }

        $subtype = $subtypeRecord->getEntityName();

        return $this->getService($subtype)->updateEntity($subtypeRecord->get('id'), $this->prepareSubtypeInput($entityName, $subtype, $input));
    }

    protected function hasSubtypes(string $entityName): bool
    {
        return !empty($this->container->get('metadata')->get(['scopes', $entityName, 'hasSubtypes']));
    }

    protected function getType(\stdClass $input): string
    {
        $type = (string)($input->type ?? '');
        if ($type === '') {
            throw new BadRequest($this->translate('typeIsRequired'));
        }

        return $type;
    }

    /**
     * The input for the given subtype of the supertype: its fields, named "<Subtype>_<field>", are given under their own
     * names, the fields of the other subtypes are left out. Without a subtype, all the fields of the subtypes are left out.
     */
    protected function prepareSubtypeInput(string $supertype, ?string $subtype, \stdClass $input): \stdClass
    {
        $prepared = new \stdClass();
        foreach (get_object_vars($input) as $key => $value) {
            $pos = strpos((string)$key, '_');
            if (empty($pos) || $this->container->get('metadata')->get(['scopes', substr($key, 0, $pos), 'supertypeId']) !== $supertype) {
                $prepared->$key = $value;
                continue;
            }

            if (substr($key, 0, $pos) === $subtype) {
                $prepared->{substr($key, $pos + 1)} = $value;
            }
        }

        return $prepared;
    }

    protected function translate(string $label): string
    {
        return $this->container->get('language')->translate($label, 'exceptions', 'ImportFeed');
    }

    protected function getService(string $name)
    {
        if (!isset($this->services[$name])) {
            $this->services[$name] = $this->container->get('serviceFactory')->create($name);
        }

        return $this->services[$name];
    }
}
