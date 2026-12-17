<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;

class InventoryImportController extends Controller
{
    /**
     * Import inventory items from the DELICATO Excel template.
     * Only accessible to authenticated superadmin users.
     */
    public function importDelicatoItems(Request $request)
    {
        // Run the import command synchronously
        $output = new \Symfony\Component\Console\Output\ConsoleOutput();
        $exitCode = Artisan::call('inventory:import-delicato-items', [], $output);

        if ($exitCode === 0) {
            return response()->json([
                'status' => 'success',
                'message' => 'Import completed successfully',
                'output' => $output->fetch(),
            ]);
        }

        return response()->json([
            'status' => 'error',
            'output' => $output->fetch(),
        ], 500);
    }
}