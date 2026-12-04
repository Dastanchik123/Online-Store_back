<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\StockDocument;
use Illuminate\Http\Request;

class StockDocumentController extends Controller
{
    public function index(Request $request)
    {
        $query = StockDocument::with(['items.product:id,name,sku,unit', 'user:id,name']);

        if ($request->filled('type')) {
            $query->where('type', $request->type);
        }

        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }

        return $query->latest('id')->paginate(min(max((int) $request->get('per_page', 15), 1), 200));
    }
}
