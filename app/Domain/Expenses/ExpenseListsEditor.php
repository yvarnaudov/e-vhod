<?php

namespace App\Domain\Expenses;

use App\Domain\Drafts\DraftEditor;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Supplier;
use App\Tenancy\BuildingAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** The windows of the expense (and contract) forms that keep the organization's expense categories and suppliers, each saved at once (DraftEditor). */
class ExpenseListsEditor extends DraftEditor
{
    /** @param  array<string, mixed>  $input  `categories` (rows of {id?, name}) and `removed.categories` */
    public function saveCategories(array $input): void
    {
        $existing = ExpenseCategory::pluck('name', 'id');
        $rows = $this->rows('categories', (array) ($input['categories'] ?? []), [
            'id' => ['nullable', 'string', Rule::in($existing->keys())],
            'name' => ['required', 'string', 'max:255'],
        ]);
        $removed = $this->removed($input, 'categories', $existing->keys());
        $this->distinct('categories', $rows, $existing, $removed, __('expenses.category_name_taken'));

        // A category that an expense has stays (in any building, also one the member does not work in).
        if ($removed && app(BuildingAccess::class)->lifted(fn () => Expense::whereIn('category_id', $removed)->exists())) {
            $this->errors->add('categories', __('expenses.category_in_use'));
        }

        $this->failIfErrors();

        DB::transaction(fn () => $this->sync(ExpenseCategory::query(), $rows, $removed, create: fn (array $row) => ['name' => $row['name']]));
    }

    /** @param  array<string, mixed>  $input  `suppliers` (rows of {id?, name, eik…}) and `removed.suppliers`; a removed one is soft-deleted, so past expenses keep its name */
    public function saveSuppliers(array $input): void
    {
        $ids = Supplier::pluck('id');
        $rows = $this->rows('suppliers', (array) ($input['suppliers'] ?? []), [
            'id' => ['nullable', 'string', Rule::in($ids)],
            'name' => ['required', 'string', 'max:255'],
            'eik' => ['nullable', 'string', 'max:20'],
            'contact_person' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'email' => ['nullable', 'email:rfc', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);
        $removed = $this->removed($input, 'suppliers', $ids);

        $this->failIfErrors();

        DB::transaction(fn () => $this->sync(Supplier::query(), $rows, $removed, create: fn (array $row) => $row));
    }
}
