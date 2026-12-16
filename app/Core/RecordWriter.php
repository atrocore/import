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

        $type = $this->getType($entityName, $input);
        $subtype = $entityName . 'Type' . ucfirst($type);
        if ($this->container->get('metadata')->get(['scopes', $subtype, 'type']) !== 'Subtype') {
            throw new BadRequest(sprintf($this->translate('noSuchType'), $type));
        }

        return (string)$this->getService($subtype)->createEntity($this->prepareSubtypeInput($entityName, $subtype, $input));
    }

    public function update(string $entityName, string $id, \stdClass $input): bool
    {
        if (!$this->hasSubtypes($entityName)) {
            return $this->getService($entityName)->updateEntity($id, $input);
        }

        $type = $this->getType($entityName, $input);

        $record = $this->container->get('entityManager')->getRepository($entityName)->get($id);
        if (!empty($record) && $type !== (string)$record->get('type')) {
            throw new BadRequest($this->translate('typeCannotBeChanged'));
        }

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

    protected function getType(string $entityName, \stdClass $input): string
    {
        $type = (string)($input->type ?? '');
        if ($type === '') {
            throw new BadRequest(sprintf(
                $this->translate('typeIsRequired'),
                $this->container->get('language')->translate($entityName, 'scopeNames')
            ));
        }

        return $type;
    }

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
