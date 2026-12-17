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

    public function handle(): int
    {
        $templatePath = $this->option('template') 
            ?: storage_path('app/inventory_templates/DELICATO_Inventory_Template.xlsx');

        if (!file_exists($templatePath)) {
            $this->error("Template not found at: $templatePath");
            return self::FAILURE;
        }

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

            // Get category and unit IDs from branch 9
            $categoryId = \DB::table('inventory_item_categories')
                ->where('name', $category)
                ->where('branch_id', self::DELICATO_BRANCH_ID)
                ->value('id');

            $unitId = \DB::table('units')
                ->where('name', $unit)
                ->where('branch_id', self::DELICATO_BRANCH_ID)
                ->value('id');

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