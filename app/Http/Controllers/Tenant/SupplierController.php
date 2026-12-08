<?php

namespace App\Http\Controllers\Tenant;

use App\Domain\Expenses\ExpenseListsEditor;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Suppliers are kept in a window on the expense and contract forms (SuppliersModal), all its changes saved at once; there is no page of their own. */
class SupplierController extends Controller
{
    public function save(Request $request): RedirectResponse
    {
        Gate::authorize('suppliers.manage');

        (new ExpenseListsEditor($request->user()))->saveSuppliers($request->all());

        return back()->with('success', __('expenses.suppliers_saved'));
    }
}
