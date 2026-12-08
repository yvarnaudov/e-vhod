<?php

namespace App\Http\Controllers\Tenant;

use App\Domain\Expenses\ExpenseListsEditor;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Expense categories are kept in a window on the expense form (CategoriesModal), all its changes saved at once; there is no page of their own. */
class ExpenseCategoryController extends Controller
{
    public function save(Request $request): RedirectResponse
    {
        Gate::authorize('expenses.manage');

        (new ExpenseListsEditor($request->user()))->saveCategories($request->all());

        return back()->with('success', __('expenses.categories_saved'));
    }
}
