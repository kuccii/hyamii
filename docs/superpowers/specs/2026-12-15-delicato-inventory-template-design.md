# DELICATO Inventory Template Design

**Date:** 2026-12-15  
**Purpose:** Build an Excel workbook for Hyamii POS inventory data entry for DELICATO restaurant (branch_id=9, restaurant_id=9).

## Overview

Create an `.xlsx` workbook that:
1. Maps 1:1 to the Hyamii `inventory_items` + `inventory_stocks` database schema
2. Pre-fills 280 ingredient names extracted from DELICATO's existing menu items
3. Includes supporting sheets for stock count, purchases, and summary dashboard
4. Uses Hyamii brand colors (Deep Teal `#002522`, Soft Amaranth `#a33b38`) and fonts (Manrope body, Hanken Grotesk headings)

## Target User

Store manager at Delicato Kigali who walks through inventory every 1-2 weeks, enters quantities and costs, and uploads into the POS.

## Data Model Mapping

### inventory_items table columns → Excel columns
| DB Column | Excel Column | Notes |
|---|---|---|
| name | B: Name | ingredient name |
| inventory_item_category_id | C: Category | dropdown from 15 categories |
| unit_id | D: Unit | dropdown from 10 units |
| unit_purchase_price | E: Unit Purchase Price | FRw, 2 decimal |
| threshold_quantity | F: Threshold Qty | FRw, 3 decimals |
| reorder_quantity | G: Reorder Qty | FRw, 3 decimals |
| preferred_supplier_id | I: Preferred Supplier | text |
| photo_path | - | (upload via POS media manager) |
| created_at/updated_at | - | (auto by POS on import) |

### inventory_stocks table columns → Excel columns
| DB Column | Excel Column | Notes |
|---|---|---|
| branch_id | - | hard-coded = 9 (Delicato Kigali) |
| quantity | H: Stock Qty | Opening count |

## Sheet Design

### Sheet 1: Items
Main data entry. Pre-populated rows with:
- Item ID (blank, auto)
- Name (ingredient name, from menu text)
- Category (dropdown: Meat & Poultry, Seafood, Dairy & Eggs, Fresh Produce, Herbs & Spices, Dry Goods, Canned Goods, Beverages, Condiments & Sauces, Baking Supplies, Oils & Vinegars, Frozen Foods, Cleaning Supplies, Kitchen Equipment, Disposables)
- Unit (dropdown: kg, g, liter, ml, piece, box, dozen, bottle, package, can)
- Unit Purchase Price
- Threshold Qty (default 5)
- Reorder Qty (default 10)
- Stock Qty
- Preferred Supplier
- Description

### Sheet 2: Stock Count
Physical count tracking:
- Date (timestamp)
- Item Name (lookup from Items sheet)
- Location (text field)
- Counted Qty
- Unit
- Notes

### Sheet 3: Purchases / Receipts
Purchase order tracker:
- Date
- Supplier
- Item Name
- Qty Received
- Unit Cost
- Invoice #
- Expected Stock After Receipt (calculated)

### Sheet 4: Summary Dashboard
KPIs:
- Total stock value (SUMPRODUCT)
- Low-stock alert count (Stock Qty < Threshold)
- Category breakdown
- Days of stock at current usage rate

## Pre-filled Content

**280 unique ingredients** extracted from Delicato menu_items.ingredients field:

Key duplicates merged:
- "eggs" = "Eggs"
- "egg" = "Eggs"
- "milk" = "Whole Milk / Skim Milk" (single category)
- "cheese" = "Mozzarella, Cheddar, Parmesan, etc." (separate ingredients)
- "butter" = "Unsalted Butter"
- "oil" = "Cooking Oil"
- "salt" = "Salt"

**Ingredient cleanup rules:**
1. Capitalize proper names (Mozzarella, Parmesan)
2. Remove parentheticals (keep "ice cream scoops" not "ice cream scoops (vanilla, chocolate, strawberry)")
3. Split compound items where logical (e.g., "Baked beans" not "baked beans")

## File Output

- Filename: `DELICATO_Inventory_Template.xlsx`
- Location: `storage/app/inventory_templates/` or user download
- Format: Excel Table with structured references
- Protection: Sheet protection disabled (users need to edit)

## Implementation Notes

1. Use PHPSpreadsheet library (already available in Laravel project at `vendor/phpoffice/phpspreadsheet`)
2. Auto-size columns on save
3. Apply banded rows for readability
4. Freeze top row and first two columns

## Success Criteria

- [ ] File downloads/creates successfully
- [ ] All 280 ingredients present (count verified)
- [ ] 10 units available as dropdown
- [ ] 15 categories available as dropdown
- [ ] Formulas calculate correctly
- [ ] Mobile-friendly column widths

## Rollback Plan

If generated file fails validation, fall back to `DELICATO_Inventory_Template_BARE.xlsx` (no pre-fill, just structure).