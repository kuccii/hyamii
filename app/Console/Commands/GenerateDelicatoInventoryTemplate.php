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
    protected $description = 'Generate the DELICATO (restaurant_id=9) Excel inventory template pre-filled with menu ingredients.';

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

    public function handle(): int
    {
        $ingredients = $this->getDelicatoIngredients();
        if (empty($ingredients)) {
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

        $this->buildItemsSheet($spreadsheet, $ingredients);
        $this->buildStockCountSheet($spreadsheet);
        $this->buildPurchasesSheet($spreadsheet);
        $this->buildSummarySheet($spreadsheet);

        $outputPath = $this->option('output')
            ?: storage_path('app/inventory_templates/DELICATO_Inventory_Template.xlsx');
        @mkdir(dirname($outputPath), 0755, true);

        (new Xlsx($spreadsheet))->save($outputPath);

        $this->info('Template generated: ' . $outputPath);
        $this->info('Pre-filled ' . count($ingredients) . ' ingredients from the DELICATO menu.');

        return self::SUCCESS;
    }

    private function buildItemsSheet(Spreadsheet $spreadsheet, array $ingredients): void
    {
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Items');

        $headers = ['Item ID', 'Name', 'Category', 'Unit', 'Unit Purchase Price',
            'Threshold Qty', 'Reorder Qty', 'Stock Qty', 'Preferred Supplier', 'Description'];
        $sheet->fromArray($headers, 'A1');
        $sheet->getStyle('A1:J1')->applyFromArray($this->headerStyle);
        $sheet->freezePane('A2');

        $row = 2;
        foreach ($ingredients as $name) {
            $sheet->setCellValue('B' . $row, $name);
            $sheet->setCellValue('F' . $row, 5);
            $sheet->setCellValue('G' . $row, 10);
            $row++;
        }
        $lastFilled = $row - 1;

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
        $cat->setShowDropDown(true);
        $sheet->setDataValidation('C2:C' . self::MAX_ROWS, $cat);

        // Unit dropdown
        $unit = new DataValidation();
        $unit->setType(DataValidation::TYPE_LIST);
        $unit->setFormula1('"' . implode(',', $this->units) . '"');
        $unit->setShowDropDown(true);
        $sheet->setDataValidation('D2:D' . self::MAX_ROWS, $unit);

        $sheet->getStyle('E2:E' . self::MAX_ROWS)->getNumberFormat()->setFormatCode('#,##0.00');

        foreach (range('A', 'J') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }
    }

    private function buildStockCountSheet(Spreadsheet $spreadsheet): void
    {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle('Stock Count');

        $sheet->fromArray(['Date', 'Item Name', 'Location', 'Counted Qty', 'Unit', 'Notes'], null, 'A1');
        $sheet->getStyle('A1:F1')->applyFromArray($this->headerStyle);
        $sheet->freezePane('A2');

        $unit = new DataValidation();
        $unit->setType(DataValidation::TYPE_LIST);
        $unit->setFormula1('"' . implode(',', $this->units) . '"');
        $unit->setShowDropDown(true);
        $sheet->setDataValidation('E2:E' . self::MAX_ROWS, $unit);

        foreach (range('A', 'F') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }
    }

    private function buildPurchasesSheet(Spreadsheet $spreadsheet): void
    {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle('Purchases');

        $sheet->fromArray(['Date', 'Supplier', 'Item Name', 'Qty Received', 'Unit Cost', 'Invoice #', 'Expected Stock After'], null, 'A1');
        $sheet->getStyle('A1:G1')->applyFromArray($this->headerStyle);
        $sheet->freezePane('A2');

        $sheet->getStyle('E2:E' . self::MAX_ROWS)->getNumberFormat()->setFormatCode('#,##0.00');

        foreach (range('A', 'G') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }
    }

    private function buildSummarySheet(Spreadsheet $spreadsheet): void
    {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle('Summary');

        $sheet->fromArray(['Metric', 'Value'], null, 'A1');
        $sheet->getStyle('A1:B1')->applyFromArray($this->headerStyle);

        $sheet->setCellValue('A2', 'Total Items');
        $sheet->setCellValue('B2', '=COUNTA(Items!B2:B' . self::MAX_ROWS . ')');

        $sheet->setCellValue('A3', 'Total Stock Value');
        $sheet->setCellValue('B3', '=SUMPRODUCT(Items!E2:E' . self::MAX_ROWS . ',Items!H2:H' . self::MAX_ROWS . ')');

        $sheet->setCellValue('A4', 'Low Stock Items');
        $sheet->setCellValue('B4', '=SUMPRODUCT((Items!B2:B' . self::MAX_ROWS . '<>"")*(Items!H2:H' . self::MAX_ROWS . '<Items!F2:F' . self::MAX_ROWS . '))');

        $sheet->setCellValue('A5', 'Filled Categories');
        $sheet->setCellValue('B5', '=SUMPRODUCT((Items!C2:C' . self::MAX_ROWS . '<>"")/COUNTIF(Items!C2:C' . self::MAX_ROWS . ',Items!C2:C' . self::MAX_ROWS . '&""))');

        $sheet->getStyle('B3')->getNumberFormat()->setFormatCode('#,##0.00');

        foreach (range('A', 'B') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }
    }

    private function getDelicatoIngredients(): array
    {
        $rows = \DB::table('menu_items as mi')
            ->join('menus as m', 'mi.menu_id', '=', 'm.id')
            ->join('branches as b', 'm.branch_id', '=', 'b.id')
            ->where('b.restaurant_id', self::DELICATO_RESTAURANT_ID)
            ->whereNotNull('mi.ingredients')
            ->where('mi.ingredients', '!=', '')
            ->pluck('mi.ingredients');

        $raw = [];
        foreach ($rows as $list) {
            foreach (explode(',', $list) as $part) {
                $part = trim($part);
                if ($part !== '') {
                    $raw[$part] = true;
                }
            }
        }

        $cleaned = [];
        foreach (array_keys($raw) as $name) {
            $clean = $this->cleanName($name);
            if ($clean !== '') {
                $cleaned[$clean] = true;
            }
        }

        $result = array_keys($cleaned);
        sort($result, SORT_NATURAL | SORT_FLAG_CASE);

        return $result;
    }

    private function cleanName(string $name): string
    {
        // Handle parentheticals: anything inside () or {} brackets removed
        $name = preg_replace('/[({][^)\]}*[)}\]]/', '', $name);
        // Handle trailing open paren without close
        $name = preg_replace('/\s*\([^)]*$/', '', $name);
        // Handle trailing unmatched closing paren
        $name = preg_replace('/[^(]*\)\s*$/', '', $name);
        $name = preg_replace('/\s+/', ' ', $name);
        $name = trim(mb_convert_case(trim($name), MB_CASE_TITLE, 'UTF-8'));
        return $name;
    }
}