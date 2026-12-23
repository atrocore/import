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

use Atro\Core\Metadata\Sources\AbstractCachedMetadataSource;

class ImportActionSettings extends AbstractCachedMetadataSource
{
    public const CACHE_NAME = 'import_action_settings';

    public function getName(): string
    {
        return self::CACHE_NAME;
    }

    public function load(): array
    {
        try {
            return $this->dbal->createQueryBuilder()
                ->select('id, import_feed_id, upload_and_import')
                ->from('action_type_import')
                ->fetchAllAssociative();
        } catch (\Throwable $e) {
            return [];
        }
    }
}
