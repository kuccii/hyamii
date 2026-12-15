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
    private const DELICATO_BRANCH_ID = 9;
    private const MAX_ROWS = 1000;

    private array $categories = []; // Loaded from DB
    private array $units = []; // Loaded from DB
    private array $categoryNameToId = []; // For dropdown values

    private array $headerStyle;

    // Keyword mapping for categorizing ingredients
    private array $categoryKeywords = [
        'Meat & Poultry' => ['beef', 'pork', 'chicken', 'bacon', 'sausage', 'ham', 'meat', 'poultry', 'fish', 'fish fillet', 'meatballs', 'steak', 'patty', 'chops', 'ribs', 'liver', 'tuna', 'seafood'],
        'Dairy & Eggs' => ['egg', 'milk', 'cheese', 'cream', 'butter', 'yogurt', 'dairy', 'cheddar', 'cream cheese', 'ice cream', 'ghee'],
        'Fresh Produce' => ['tomato', 'onion', 'potato', 'carrot', 'cabbage', 'lettuce', 'spinach', 'avocado', 'fruit', 'mango', 'pineapple', 'banana', 'apple', 'lettuce', 'greens', 'vegetable', 'herb', 'ginger', 'seasonal fruits', 'mixed vegetables', 'cassava', 'avocado'],
        'Herbs & Spices' => ['spice', 'spices', 'herb', 'ginger', 'garlic', 'curry', 'thai spices', 'punjabi spices', 'caribbean spices'],
        'Dry Goods' => ['rice', 'noodle', 'pasta', 'spaghetti', 'macaroni', 'lentils', 'flour', 'sugar', 'salt', 'oil', 'cereal', 'quinoa', 'semolina', 'bread crumb', 'cornstarch', 'maize flour', 'ugali', 'wheat', 'noodles'],
        'Canned Goods' => ['canned', 'pickle', 'jam', 'syrup', 'condiment', 'sauce'],
        'Beverages' => ['tea', 'coffee', 'espresso', 'milk', 'soda', 'juice', 'beverage', 'drink', 'champagne', 'wine', 'spirit', 'whisky', 'vodka', 'gin', 'rum', 'tequila', 'chocolate'],
        'Condiments & Sauces' => ['sauce', 'glaze', 'marinade', 'ketchup', 'mayonnaise', 'mustard', 'BBQ', 'barbecue', 'soy sauce', 'vinegar'],
        'Baking Supplies' => ['flour', 'sugar', 'yeast', 'baking', 'cake', 'cookie', 'pastry', 'bread', 'biscuit', 'wheat', 'cocoa', 'chocolate', 'icing', 'butter', 'shortening', 'oil', 'ice cream'],
        'Oils & Vinegars' => ['oil', 'olive oil', 'vegetable oil', 'vinegar', 'citrus', 'fruit juice'],
        'Frozen Foods' => ['frozen', 'ice cream', 'ice', 'frozen'],
        'Cleaning Supplies' => ['soap', 'cleaner', 'detergent', 'cleaning', 'dish soap', 'paper towel', 'towel', 'lubricant'],
        'Kitchen Equipment' => ['knife', 'plate', 'bowl', 'pan', 'pot', 'cutting board', 'spoon', 'fork', 'napkin', 'container', 'jar', 'bottle', 'tin'],
        'Disposables' => ['napkin', 'towel', 'wrapper', 'bag', 'packing', 'box', 'packaging', 'foil', 'plastic', 'disposable'],
    ];

    public function handle(): int
    {
        // Load categories and units from database
        $this->loadCategoriesAndUnits();

        $ingredients = $this->getDelicatoIngredients();
        if (empty($ingredients)) {
            $this->error('No ingredients found for DELICATO (restaurant_id=' . self::DELICATO_RESTAURANT_ID . ').');
            return self::FAILURE;
        }

        // Classify ingredients by keyword matching
        $ingredientsWithCat = $this->classifyIngredients($ingredients);

        $this->info('Found ' . count($ingredients) . ' unique ingredients');
        $this->info('Categories: ' . implode(', ', $this->categories));
        $this->info('Units: ' . implode(', ', $this->units));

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
        // Set default font for all sheets (optional - works in newer PhpSpreadsheet versions)
        // $spreadsheet->getDefaultFont()->setName('Manrope');
        // $spreadsheet->getDefaultFont()->setSize(11);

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

    /**
     * Load categories and units from database for branch 9
     */
    private function loadCategoriesAndUnits(): void
    {
        // Load inventory item categories from DB
        $categories = \DB::table('inventory_item_categories')
            ->where('branch_id', self::DELICATO_BRANCH_ID)
            ->orderBy('id')
            ->get();

        foreach ($categories as $cat) {
            $this->categories[] = $cat->name;
            $this->categoryNameToId[$cat->name] = $cat->id;
        }

        // Load units from DB
        $units = \DB::table('units')
            ->where('branch_id', self::DELICATO_BRANCH_ID)
            ->orderBy('id')
            ->get();

        foreach ($units as $unit) {
            $this->units[] = $unit->name;
            $this->unitNameToId[$unit->name] = $unit->id;
        }
    }

    /**
     * Extract distinct ingredients from menu_items for branch 9
     */
    private function getDelicatoIngredients(): array
    {
        // Get all ingredients from menu_items for branch 9
        // menu_items has branch_id directly, so we query directly
        $menuItems = \DB::table('menu_items')
            ->where('branch_id', self::DELICATO_BRANCH_ID)
            ->whereNotNull('ingredients')
            ->where('ingredients', '!=', '')
            ->pluck('ingredients');

        $ingredients = [];
        foreach ($menuItems as $ingredientsString) {
            foreach (explode(',', $ingredientsString) as $part) {
                $clean = $this->cleanName(trim($part));
                if ($clean !== '' && !in_array($clean, $ingredients, true)) {
                    $ingredients[] = $clean;
                }
            }
        }

        return $ingredients;
    }

    /**
     * Classify ingredients by keyword matching to categories
     */
    private function classifyIngredients(array $ingredients): array
    {
        $result = [];
        foreach ($this->categories as $cat) {
            $result[$cat] = [];
        }
        $result['Uncategorized'] = []; // For items that don't match any category

        foreach ($ingredients as $ingredient) {
            $lowerIngredient = strtolower($ingredient);
            $matchedCategory = null;

            foreach ($this->categoryKeywords as $category => $keywords) {
                foreach ($keywords as $keyword) {
                    if (strpos($lowerIngredient, $keyword) !== false || strpos($lowerIngredient, $keyword) !== false) {
                        $matchedCategory = $category;
                        break 2;
                    }
                }
            }

            if ($matchedCategory === null) {
                $matchedCategory = 'Uncategorized';
            }

            if (!isset($result[$matchedCategory])) {
                $result[$matchedCategory] = [];
            }
            if (!in_array($ingredient, $result[$matchedCategory], true)) {
                $result[$matchedCategory][] = $ingredient;
            }
        }

        // Sort ingredients within each category
        foreach ($result as $cat => &$items) {
            sort($items, SORT_NATURAL | SORT_FLAG_CASE);
        }

        // Remove Uncategorized if empty
        if (empty($result['Uncategorized'])) {
            unset($result['Uncategorized']);
        }

        return $result;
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

        // Category dropdown - use actual category names from DB
        $cat = new DataValidation();
        $cat->setType(DataValidation::TYPE_LIST);
        $cat->setFormula1('"' . implode(',', $this->categories) . '"');
        $cat->setShowDropDown(true);
        $sheet->setDataValidation('C2:C' . self::MAX_ROWS, $cat);

        // Unit dropdown - use actual unit names from DB
        $unit = new DataValidation();
        $unit->setType(DataValidation::TYPE_LIST);
        $unit->setFormula1('"' . implode(',', $this->units) . '"');
        $unit->setShowDropDown(true);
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

    private function cleanName(string $name): string
    {
        // Remove content within parentheses/brackets at end
        $name = preg_replace('/\s*\([^)]*$/', '', $name);
        // Remove content within brackets
        $name = preg_replace('/[({][^)\]}*[)}\]]/', '', $name);
        // Normalize whitespace
        $name = preg_replace('/\s+/', ' ', $name);
        $name = trim(mb_convert_case(trim($name), MB_CASE_TITLE, 'UTF-8'));
        return $name;
    }
}