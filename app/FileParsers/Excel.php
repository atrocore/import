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

namespace Import\FileParsers;

use Atro\Core\EventManager\Event;
use Atro\Core\Exceptions\BadRequest;
use Atro\Entities\File;
use Import\Core\ExcelRowReadFilter;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory as SpreadsheetFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

class Excel extends Csv
{
    public function getFileSheetsNames(File $attachment)
    {
        $path = $this->getLocalFilePath($attachment);

        $reader = SpreadsheetFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);

        try {
            $data = $reader->listWorksheetNames($path);
        } catch (\Throwable $e) {
            $data = [];
        }

        return $data;
    }

    public function getFileData(File $attachment, int $offset = 0, ?int $limit = null): ?array
    {
        $sheetIndex = $this->data['sheet'] ?? 0;

        $path = $this->getLocalFilePath($attachment);

        if (!file_exists($path)) {
            throw new BadRequest("File '$path' does not exist.");
        }

        $reader = SpreadsheetFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);

        $sheetNames = $reader->listWorksheetNames($path);
        $sheetName  = $sheetNames[$sheetIndex] ?? null;

        if ($sheetName !== null) {
            $reader->setLoadSheetsOnly([$sheetName]);
        }

        $startRow = $offset + 1;
        $endRow   = $limit !== null ? $offset + $limit : PHP_INT_MAX;

        $readFilter = new ExcelRowReadFilter($startRow, $endRow);

        $reader->setReadFilter($readFilter);

        $worksheet = $reader->load($path)->getSheet(0);

        $data = [];
        foreach ($worksheet->getRowIterator() as $row) {
            $dataRow      = [];
            $cellIterator = $row->getCellIterator();
            $cellIterator->setIterateOnlyExistingCells(false);
            foreach ($cellIterator as $cell) {
                $value = $cell->getDataType() === DataType::TYPE_FORMULA
                    ? ($cell->getOldCalculatedValue() ?? $cell->getValue())
                    : $cell->getValue();

                if (is_bool($value)) {
                    $value = $value ? 'true' : 'false';
                }

                $dataRow[] = $value;
            }

            if (array_filter($dataRow, fn($v) => $v !== null)) {
                $data[] = $dataRow;
            }
        }

        $worksheet->disconnectCells();
        unset($worksheet);

        if (empty($data)) {
            return null;
        }

        return $this->container->get('eventManager')
            ->dispatch('ImportFileParser', 'afterGetFileData', new Event(['data' => $data, 'attachment' => $attachment, 'type' => 'excel']))
            ->getArgument('data');
    }

    public function hasFileData(File $attachment): bool
    {
        $sheet = $this->data['sheet'] ?? 0;
        $path = $this->getLocalFilePath($attachment);

        if (!file_exists($path)) {
            return true;
        }

        $reader = SpreadsheetFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);

        $rowCount = 0;
        foreach ($reader->load($path)->getSheet($sheet)->getRowIterator() as $row) {
            if (++$rowCount > 1) {
                return true;
            }
        }

        return false;
    }

    public function createFileContent(array $data): string
    {
        $tmpFilePath = tempnam(sys_get_temp_dir(), 'excel_');

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        $row = 1;
        foreach ($data as $rowData) {
            $column = 1;
            foreach ($rowData as $cellData) {
                $sheet->setCellValue(Coordinate::stringFromColumnIndex($column) . $row, $cellData);
                $column++;
            }
            $row++;
        }

        $writer = SpreadsheetFactory::createWriter($spreadsheet, 'Xlsx');
        $writer->save($tmpFilePath);

        $fileContent = file_get_contents($tmpFilePath);

        unlink($tmpFilePath);

        return $fileContent;
    }

    public function convertToUTF8(string $filename): void
    {
    }
}
