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

namespace Import\MetadataPasses;

use Atro\Core\Metadata\CompilationContext;
use Atro\Core\Metadata\Interfaces\MetadataPassInterface;
use Atro\MetadataSources\DynamicActions;
use Import\MetadataSources\CustomProcessingTypes;
use Import\MetadataSources\ImportActionSettings;

final class AddImportJobFiltersAndActions implements MetadataPassInterface
{
    private CompilationContext $context;

    public static function getLoadOrder(): int
    {
        return 5110;
    }

    public function process(array &$metadata, CompilationContext $context): void
    {
        $this->context = $context;

        if (!empty($metadata['scopes']['Attribute'])) {
            $metadata['entityDefs']['ImportConfiguratorItem']['fields']['entityAttribute'] = [
                'type' => 'link'
            ];
            $metadata['entityDefs']['ImportConfiguratorItem']['links']['entityAttribute'] = [
                'type'   => 'belongsTo',
                'entity' => 'Attribute'
            ];
        }

        foreach ($metadata['entityDefs'] as $scope => $scopeData) {
            if (empty($scopeData['fields'])) {
                continue;
            }

            $metadata['entityDefs'][$scope]['fields']['filterCreateImportJob'] = [
                'type'                      => 'enum',
                'notStorable'               => true,
                'view'                      => 'import:views/fields/filter-import-job',
                'scope'                     => $scope,
                'layoutDetailDisabled'      => true,
                'layoutDetailSmallDisabled' => true,
                'layoutListDisabled'        => true,
                'layoutListSmallDisabled'   => true,
                'layoutMassUpdateDisabled'  => true,
                'exportDisabled'            => true,
                'importDisabled'            => true,
                'textFilterDisabled'        => true,
                'emHidden'                  => true,
                'openApiDisabled'           => true
            ];

            $metadata['entityDefs'][$scope]['fields']['filterUpdateImportJob'] = [
                'type'                      => 'enum',
                'notStorable'               => true,
                'view'                      => 'import:views/fields/filter-import-job',
                'scope'                     => $scope,
                'layoutDetailDisabled'      => true,
                'layoutDetailSmallDisabled' => true,
                'layoutListDisabled'        => true,
                'layoutListSmallDisabled'   => true,
                'layoutMassUpdateDisabled'  => true,
                'exportDisabled'            => true,
                'importDisabled'            => true,
                'textFilterDisabled'        => true,
                'emHidden'                  => true,
                'openApiDisabled'           => true
            ];
        }

        $importSettings = $this->getImportActionSettings();
        foreach ($this->getDynamicActions() as $action) {
            if ($action['type'] === 'import' && !empty($action['source_entity']) && !empty($action['usage'])) {
                $params = [
                    'acl' => [
                        'scope'  => 'ImportFeed',
                        'action' => 'read',
                    ]
                ];

                if ($action['usage'] === 'entity') {
                    $settings = $importSettings[$action['id']] ?? [];
                    if (!empty($settings['upload_and_import'])) {
                        $params['type'] = 'uploadAndImport';
                        $params['importFeedId'] = $settings['import_feed_id'] ?? null;
                        $params['inBackground'] = $action['in_background'] ?? false;
                    }
                }

                $defsKey = "dynamic" . ucfirst($action['usage']) . "Actions";

                foreach ($metadata['clientDefs'][$action['source_entity']][$defsKey] ?? [] as $key => $recordAction) {
                    if ($recordAction['id'] === $action['id']) {
                        $metadata['clientDefs'][$action['source_entity']][$defsKey][$key] = array_merge($recordAction, $params);
                        break;
                    }
                }
            }
        }

        foreach ($context->getSource(CustomProcessingTypes::class) as $type => $processingType) {
            $metadata['app']['processingTypes'][$type] = $processingType;
        }
    }

    private function getDynamicActions(): array
    {
        if (!$this->context->getConfig('isInstalled', false)) {
            return [];
        }

        return $this->context->getSource(DynamicActions::class);
    }

    private function getImportActionSettings(): array
    {
        if (!$this->context->getConfig('isInstalled', false)) {
            return [];
        }

        return array_column($this->context->getSource(ImportActionSettings::class), null, 'id');
    }
}
