<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class GenerateDelicatoInventoryTemplate extends Command
{
    protected $signature = 'inventory:generate-delicato-template {--output= : Output file path}';
    protected $description = 'Generate the DELICATO Excel inventory template with categories as sheets.';

    private const DELICATO_RESTAURANT_ID = 9;
    private const MAX_ROWS = 1000;

    private array $categories = [
        'Meat & Poultry', 'Seafood', 'Dairy & Eggs', 'Fresh Produce',
        'Herbs & Spices', 'Dry Goods', 'Canned Goods', 'Beverages',
        'Condiments & Sauces', 'Baking Supplies', 'Oils & Vinegars',
        'Frozen Foods', 'Cleaning Supplies', 'Kitchen Equipment', 'Disposables',
    ];

    private array $units = [
        'Piece', 'Gram', 'Kilogram', 'Liter', 'Milliliter',
        'Bottle', 'Box', 'Can', 'Dozen', 'Package',
    ];

    private array $headerStyle;

    private array $categoryIds = [
        1 => 'Meat & Poultry', 2 => 'Seafood', 3 => 'Dairy & Eggs',
        4 => 'Fresh Produce', 5 => 'Herbs & Spices', 6 => 'Dry Goods',
        7 => 'Canned Goods', 8 => 'Beverages', 9 => 'Condiments & Sauces',
        10 => 'Baking Supplies', 11 => 'Oils & Vinegars', 12 => 'Frozen Foods',
        13 => 'Cleaning Supplies', 14 => 'Kitchen Equipment', 15 => 'Disposables',
    ];

    public function handle(): int
    {
        $ingredientsWithCat = $this->getDelicatoIngredientsWithCategory();
        if (empty($ingredientsWithCat)) {
            $this->error('No ingredients found for DELICATO (restaurant_id=' . self::DELICATO_RESTAURANT_ID . ').');
            return self::FAILURE;
        }

        $this->headerStyle = [
            'font' => [
                'bold' => true,
                'size' => 11,
                'name' => 'Hanken Grotesk',
                'color' => ['rgb' => 'FFFFFF'],
            ],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '002522']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]],
        ];

        $spreadsheet = new Spreadsheet();

        // Set default font for all sheets
        $spreadsheet->getDefaultFont()->setName('Manrope');
        $spreadsheet->getDefaultFont()->setSize(11);

        // Create Items sheet (first sheet)
        $itemsSheet = $spreadsheet->getActiveSheet();
        $itemsSheet->setTitle('Items');
        $this->buildItemsSheet($itemsSheet, $ingredientsWithCat);

        // Create Stock Count sheet
        $stockCountSheet = $spreadsheet->createSheet();
        $stockCountSheet->setTitle('Stock Count');
        $this->buildStockCountSheet($stockCountSheet);

        // Create Purchases sheet
        $purchasesSheet = $spreadsheet->createSheet();
        $purchasesSheet->setTitle('Purchases');
        $this->buildPurchasesSheet($purchasesSheet);

        // Create Summary sheet
        $summarySheet = $spreadsheet->createSheet();
        $summarySheet->setTitle('Summary');
        $this->buildSummarySheet($summarySheet);

        $outputPath = $this->option('output')
            ?: storage_path('app/inventory_templates/DELICATO_Inventory_Template.xlsx');
        @mkdir(dirname($outputPath), 0755, true);

        (new Xlsx($spreadsheet))->save($outputPath);

        $totalItems = array_sum(array_map('count', $ingredientsWithCat));
        $this->info('Template generated: ' . $outputPath);
        $this->info('Total items: ' . $totalItems . ' across ' . count($ingredientsWithCat) . ' categories');

        return self::SUCCESS;
    }

    private function buildItemsSheet($sheet, array $ingredientsWithCat): void
    {
        $headers = ['Item ID', 'Name', 'Category', 'Unit', 'Unit Purchase Price',
            'Threshold Qty', 'Reorder Qty', 'Stock Qty', 'Preferred Supplier', 'Description'];
        $sheet->fromArray($headers, 'A1');
        $sheet->getStyle('A1:J1')->applyFromArray($this->headerStyle);
        $sheet->freezePane('A2');
        $sheet->getColumnDimension('A')->setAutoSize(true);

        $row = 2;
        foreach ($ingredientsWithCat as $category => $items) {
            foreach ($items as $name) {
                $sheet->setCellValue('B' . $row, $name);
                $sheet->setCellValue('C' . $row, $category);
                $sheet->setCellValue('F' . $row, 5); // Default threshold
                $sheet->setCellValue('G' . $row, 10); // Default reorder qty
                $row++;
            }
        }

        $lastFilled = $row - 1;

        // Apply zebra striping
        for ($r = 2; $r <= $lastFilled; $r++) {
            if ($r % 2 === 0) {
                $sheet->getStyle('A' . $r . ':J' . $r)->applyFromArray([
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EAF4F2']],
                ]);
            }
        }

        // Category dropdown
        $cat = new DataValidation();
        $cat->setType(DataValidation::TYPE_LIST);
        $cat->setFormula1('"' . implode(',', $this->categories) . '"');
        $cat->setShowDropDown(false);
        $sheet->setDataValidation('C2:C' . self::MAX_ROWS, $cat);

        // Unit dropdown
        $unit = new DataValidation();
        $unit->setType(DataValidation::TYPE_LIST);
        $unit->setFormula1('"' . implode(',', $this->units) . '"');
        $unit->setShowDropDown(false);
        $sheet->setDataValidation('D2:D' . self::MAX_ROWS, $unit);

        // Number format for price columns
        $sheet->getStyle('E2:E' . self::MAX_ROWS)->getNumberFormat()->setFormatCode('#,##0.00');

        // Auto-size columns
        foreach (range('A', 'J') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }
    }

    private function buildStockCountSheet($sheet): void
    {
        $headers = ['Date', 'Item Name', 'Location', 'Counted Qty', 'Unit', 'Notes'];
        $sheet->fromArray($headers, 'A1');
        $sheet->getStyle('A1:F1')->applyFromArray($this->headerStyle);
        $sheet->freezePane('A2');

        // Date format
        $sheet->getStyle('A2:A' . self::MAX_ROWS)->getNumberFormat()->setFormatCode('yyyy-mm-dd');

        // Auto-size columns
        foreach (range('A', 'F') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }
    }

    private function buildPurchasesSheet($sheet): void
    {
        $headers = ['Date', 'Supplier', 'Item Name', 'Qty Received', 'Unit Cost', 'Invoice #', 'Expected Stock After Receipt'];
        $sheet->fromArray($headers, 'A1');
        $sheet->getStyle('A1:G1')->applyFromArray($this->headerStyle);
        $sheet->freezePane('A2');

        // Date format
        $sheet->getStyle('A2:A' . self::MAX_ROWS)->getNumberFormat()->setFormatCode('yyyy-mm-dd');

        // Number formats
        $sheet->getStyle('E2:E' . self::MAX_ROWS)->getNumberFormat()->setFormatCode('#,##0.00');

        // Auto-size columns
        foreach (range('A', 'G') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }
    }

    private function buildSummarySheet($sheet): void
    {
        $headers = ['Category', 'Item Count'];
        $sheet->fromArray($headers, 'A1');
        $sheet->getStyle('A1:B1')->applyFromArray($this->headerStyle);
        $sheet->freezePane('A2');

        $row = 2;
        foreach ($this->categories as $cat) {
            $sheet->setCellValue('A' . $row, $cat);
            $row++;
        }

        $sheet->setCellValue('A' . $row, 'TOTAL');
        $sheet->setCellValue('B' . $row, '=COUNTA(A2:A' . ($row - 1) . ')');
        $sheet->getStyle('B' . $row)->getNumberFormat()->setFormatCode('#,##0');

        // Auto-size columns
        foreach (range('A', 'B') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }
    }

    private function getDelicatoIngredientsWithCategory(): array
    {
        $rows = \DB::table('menu_items as mi')
            ->join('menus as m', 'mi.menu_id', '=', 'm.id')
            ->join('branches as b', 'm.branch_id', '=', 'b.id')
            ->select('mi.ingredients', 'mi.category_id', 'mi.unit_id')
            ->where('b.restaurant_id', self::DELICATO_RESTAURANT_ID)
            ->whereNotNull('mi.ingredients')
            ->where('mi.ingredients', '!=', '')
            ->get();

        $result = [];
        foreach ($this->categories as $cat) {
            $result[$cat] = [];
        }

        foreach ($rows as $row) {
            $catName = $this->categoryIds[$row->category_id] ?? 'Other';
            if (!isset($result[$catName])) {
                $result[$catName] = [];
            }

            foreach (explode(',', $row->ingredients) as $part) {
                $clean = $this->cleanName(trim($part));
                if ($clean !== '' && !in_array($clean, $result[$catName], true)) {
                    $result[$catName][] = $clean;
                }
            }
        }

        // Sort ingredients within each category
        foreach ($result as $cat => &$items) {
            sort($items, SORT_NATURAL | SORT_FLAG_CASE);
        }

        return $result;
    }

    private function cleanName(string $name): string
    {
        $name = preg_replace('/[({][^)\]}*[)}\]]/', '', $name);
        $name = preg_replace('/\s*\([^)]*$/', '', $name);
        $name = preg_replace('/[^(]*\)\s*$/', '', $name);
        $name = preg_replace('/\s+/', ' ', $name);
        $name = trim(mb_convert_case(trim($name), MB_CASE_TITLE, 'UTF-8'));
        return $name;
    }
}