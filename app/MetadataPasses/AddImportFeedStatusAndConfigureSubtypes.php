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

final class AddImportFeedStatusAndConfigureSubtypes implements MetadataPassInterface
{
    public static function getLoadOrder(): int
    {
        return 110;
    }

    public function process(array &$metadata, CompilationContext $context): void
    {
        $metadata['entityDefs']['ImportFeed']['fields']['lastStatus'] = [
            'type'           => 'enum',
            'notStorable'    => true,
            'filterDisabled' => true,
            'readOnly'       => true,
            'options'        => $metadata['entityDefs']['ImportJob']['fields']['state']['options'],
            'optionColors'   => $metadata['entityDefs']['ImportJob']['fields']['state']['optionColors']
        ];

        $this->prepareSubtypeClientDefs($metadata);
    }

    private function prepareSubtypeClientDefs(array &$data): void
    {
        $clientDefs = $data['clientDefs']['ImportFeed'] ?? [];

        foreach ($data['scopes'] ?? [] as $scope => $scopeDefs) {
            if (($scopeDefs['type'] ?? null) !== 'Subtype' || ($scopeDefs['supertypeId'] ?? null) !== 'ImportFeed') {
                continue;
            }

            foreach (['iconClass', 'confirm', 'bottomPanels'] as $key) {
                if (isset($clientDefs[$key])) {
                    $data['clientDefs'][$scope][$key] ??= $clientDefs[$key];
                }
            }

            $data['clientDefs'][$scope]['views']['detail'] ??= $clientDefs['views']['detail'];
            $data['clientDefs'][$scope]['recordViews']['detail'] ??= $clientDefs['recordViews']['detail'];
        }
    }
}
