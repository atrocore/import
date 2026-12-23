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

namespace Import\MetadataSources;

use Atro\Core\Metadata\Sources\Interfaces\LiveMetadataSourceInterface;
use Atro\Core\Utils\Util;
use Import\Console\CreateImportProcessingType;
use Import\ProcessingTypes\AbstractProcessingType;

class CustomProcessingTypes implements LiveMetadataSourceInterface
{
    public function load(): array
    {
        $fileNames = Util::scanDir(CreateImportProcessingType::DIR);
        sort($fileNames, SORT_STRING);

        $types = [];
        foreach ($fileNames as $fileName) {
            $type = str_replace('.php', '', $fileName);
            $className = "\\ImportProcessingTypes\\$type";
            if (is_a($className, AbstractProcessingType::class, true)) {
                $types[$type] = [
                    'label'       => $className::getTypeLabel(),
                    'description' => $className::getDescription(),
                    'entityName'  => $className::getEntityName(),
                    'className'   => $className,
                ];
            }
        }

        return $types;
    }
}
