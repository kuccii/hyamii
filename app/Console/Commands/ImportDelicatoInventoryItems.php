<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;

class ImportDelicatoInventoryItems extends Command
{
    protected $signature = 'inventory:import-delicato-items {--template= : Path to template file}';
    protected $description = 'Import inventory items from DELICATO Excel template into database';

    private const DELICATO_BRANCH_ID = 9;
    private const MAX_ROWS = 1000;

    // Keyword mapping for inferring units from ingredient names
    private array $unitKeywords = [
        'Piece' => ['piece', 'pc'],
        'Gram' => ['g', 'grams', 'gr'],
        'Kilogram' => ['kg', 'kilogram', 'kilo'],
        'Liter' => ['l', 'liters', 'lt', 'liter'],
        'Milliliter' => ['ml', 'milliliters', 'mls'],
        'Bottle' => ['bottle', 'bot'],
        'Box' => ['box', 'carton', 'crate'],
        'Can' => ['can', 'tin', 'canned'],
        'Dozen' => ['dozen', 'dz'],
        'Package' => ['package', 'pkg', 'pack'],
    ];

    // Cache for units loaded from DB
    private array $unitNameToId = [];

    // Cache for categories loaded from DB  
    private array $categoryNameToId = [];

    private function loadUnits(): void
    {
        $units = \DB::table('units')
            ->where('branch_id', self::DELICATO_BRANCH_ID)
            ->get();
        foreach ($units as $unit) {
            $this->unitNameToId[$unit->name] = $unit->id;
        }
    }

    private function loadCategories(): void
    {
        $categories = \DB::table('inventory_item_categories')
            ->where('branch_id', self::DELICATO_BRANCH_ID)
            ->get();
        foreach ($categories as $cat) {
            $this->categoryNameToId[$cat->name] = $cat->id;
        }
    }

    /**
     * Get default unit ID (first available unit)
     */
    private function getDefaultUnitId(): int
    {
        // Return first unit in cache (typically Piece)
        return reset($this->unitNameToId);
    }

    /**
     * Infer unit from ingredient name using keyword matching
     */
    private function inferUnit(string $ingredientName): int
    {
        $lowerName = strtolower($ingredientName);
        
        foreach ($this->unitKeywords as $unitName => $keywords) {
            foreach ($keywords as $keyword) {
                if (strpos($lowerName, $keyword) !== false || strpos($keyword, $lowerName) !== false) {
                    if (isset($this->unitNameToId[$unitName])) {
                        return $this->unitNameToId[$unitName];
                    }
                }
            }
        }
        
        // Fall back to default unit (Piece or first available)
        return $this->getDefaultUnitId();
    }

    /**
     * Infer category from ingredient name using keyword matching
     * Returns category ID (int) to match how it's used in the import loop
     */
    private function inferCategory(string $ingredientName): ?int
    {
        $lowerName = strtolower($ingredientName);
        
        $categoryKeywords = [
            'Meat & Poultry' => ['beef', 'pork', 'chicken', 'bacon', 'sausage', 'ham', 'meat', 'poultry', 'fish', 'fish fillet', 'meatballs', 'steak', 'patty', 'chops', 'ribs', 'liver', 'tuna', 'seafood'],
            'Dairy & Eggs' => ['egg', 'milk', 'cheese', 'cream', 'butter', 'yogurt', 'dairy', 'cheddar', 'cream cheese', 'ice cream', 'ghee'],
            'Fresh Produce' => ['tomato', 'onion', 'potato', 'carrot', 'cabbage', 'lettuce', 'spinach', 'avocado', 'fruit', 'mango', 'pineapple', 'banana', 'apple', 'lettuce', 'greens', 'vegetable', 'herb', 'ginger', 'seasonal fruits', 'mixed vegetables', 'cassava', 'avocado'],
            'Herbs & Spices' => ['spice', 'spices', 'herb', 'ginger', 'garlic', 'curry', 'thai spices', 'punjabi spices', 'caribbean spices'],
            'Dry Goods' => ['rice', 'noodle', 'pasta', 'spaghetti', 'macaroni', 'lentils', 'flour', 'sugar', 'salt', 'oil', 'cereal', 'quinoa', 'semolina', 'bread crumb', 'cornstarch', 'maize flour', 'ugali', 'wheat', 'noodles'],
            'Beverages' => ['tea', 'coffee', 'espresso', 'milk', 'soda', 'juice', 'beverage', 'drink', 'champagne', 'wine', 'spirit', 'whisky', 'vodka', 'gin', 'rum', 'tequila', 'chocolate'],
            'Condiments & Sauces' => ['sauce', 'glaze', 'marinade', 'ketchup', 'mayonnaise', 'mustard', 'BBQ', 'barbecue', 'soy sauce', 'vinegar'],
            'Baking Supplies' => ['flour', 'sugar', 'yeast', 'baking', 'cake', 'cookie', 'pastry', 'bread', 'biscuit', 'wheat', 'cocoa', 'chocolate', 'icing', 'butter', 'shortening', 'oil', 'ice cream'],
            'Oils & Vinegars' => ['oil', 'olive oil', 'vegetable oil', 'vinegar', 'citrus', 'fruit juice'],
            'Frozen Foods' => ['frozen', 'ice cream', 'ice', 'frozen'],
            'Cleaning Supplies' => ['soap', 'cleaner', 'detergent', 'cleaning', 'dish soap', 'paper towel', 'towel', 'lubricant'],
            'Kitchen Equipment' => ['knife', 'plate', 'bowl', 'pan', 'pot', 'cutting board', 'spoon', 'fork', 'napkin', 'container', 'jar', 'bottle', 'tin'],
            'Disposables' => ['napkin', 'towel', 'wrapper', 'bag', 'packing', 'box', 'packaging', 'foil', 'plastic', 'disposable'],
            'Seafood' => ['fish', 'shrimp', 'prawn', 'crab', 'lobster', 'mussel', 'clam'],
            'Canned Goods' => ['canned', 'pickle', 'jam', 'syrup', 'condiment', 'sauce'],
        ];
        
        foreach ($categoryKeywords as $category => $keywords) {
            foreach ($keywords as $keyword) {
                if (strpos($lowerName, $keyword) !== false) {
                    return $this->categoryNameToId[$category] ?? null;
                }
            }
        }
        
        // Fall back to first available category ID instead of returning string
        return $this->getDefaultCategoryId();
    }

    /**
     * Get default category ID (first available category)
     */
    private function getDefaultCategoryId(): int
    {
        // Return first category ID in cache
        return reset($this->categoryNameToId) ?: 0;
    }

    public function handle(): int
    {
        $templatePath = $this->option('template') 
            ?: storage_path('app/inventory_templates/DELICATO_Inventory_Template.xlsx');

        if (!file_exists($templatePath)) {
            $this->error("Template not found at: $templatePath");
            return self::FAILURE;
        }

        // Load categories and units from DB
        $this->loadUnits();
        $this->loadCategories();

        $reader = new Xlsx();
        $spreadsheet = $reader->load($templatePath);

        $itemsSheet = $spreadsheet->getSheetByName('Items');
        if (!$itemsSheet) {
            $this->error('Items sheet not found in template');
            return self::FAILURE;
        }

        $highestRow = $itemsSheet->getHighestDataRow();
        $itemsCount = $highestRow - 1;
        
        $this->info("Found $itemsCount rows in template");
        $this->info("Importing inventory items for DELICATO (branch_id=" . self::DELICATO_BRANCH_ID . ")...");

        $imported = 0;
        $skipped = 0;
        $errors = 0;

        $bar = $this->output->createProgressBar($itemsCount);
        $bar->start();

        for ($row = 2; $row <= $highestRow; $row++) {
            $bar->advance();

            $name = trim($itemsSheet->getCell('B' . $row)->getValue());
            $category = trim($itemsSheet->getCell('C' . $row)->getValue());
            $unit = trim($itemsSheet->getCell('D' . $row)->getValue());

            if (empty($name)) {
                continue;
            }

            // Infer category if empty or "Uncategorized" (from keyword matching)
            // Template has "Uncategorized" written in some cells instead of being empty
            if (empty($category) || $category === 'Uncategorized') {
                $categoryId = $this->inferCategory($name);
            } else {
                $categoryId = $this->categoryNameToId[$category] ?? null;
            }

            // Infer unit if empty (from keyword matching)
            if (empty($unit)) {
                $unitId = $this->inferUnit($name);
            } else {
                $unitId = $this->unitNameToId[$unit] ?? null;
            }

            if (!$categoryId) {
                $this->warn("  Row $row: Category '$category' not found for branch " . self::DELICATO_BRANCH_ID);
                $errors++;
                continue;
            }

            if (!$unitId) {
                $this->warn("  Row $row: Unit '$unit' not found for branch " . self::DELICATO_BRANCH_ID);
                $errors++;
                continue;
            }

            // Check if already exists
            $exists = \DB::table('inventory_items')
                ->where('name', $name)
                ->where('branch_id', self::DELICATO_BRANCH_ID)
                ->exists();

            if ($exists) {
                $skipped++;
                continue;
            }

            try {
                \DB::table('inventory_items')->insert([
                    'name' => $name,
                    'description' => '',
                    'inventory_item_category_id' => $categoryId,
                    'unit_id' => $unitId,
                    'threshold_quantity' => 5,
                    'preferred_supplier_id' => null,
                    'photo_path' => null,
                    'reorder_quantity' => 10,
                    'unit_purchase_price' => 0,
                    'branch_id' => self::DELICATO_BRANCH_ID,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $imported++;
                $this->line("  Imported: $name");
            } catch (\Exception $e) {
                $this->error("  Error importing $name: " . $e->getMessage());
                $errors++;
            }
        }

        $bar->finish();
        $this->newLine();

        $this->info('=== Import Summary ===');
        $this->info("Imported: $imported items");
        $this->info("Skipped (already exists): $skipped items");
        $this->info("Errors/Warnings: $errors items");

        if (\DB::table('inventory_items')->where('branch_id', self::DELICATO_BRANCH_ID)->count() > 0) {
            $total = \DB::table('inventory_items')->where('branch_id', self::DELICATO_BRANCH_ID)->count();
            $this->info("Total inventory items for branch " . self::DELICATO_BRANCH_ID . ": $total");
        }

        return $errors > 0 ? self::FAILURE : self::SUCCESS;
    }
}