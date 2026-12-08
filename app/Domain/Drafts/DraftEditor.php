<?php

namespace App\Domain\Drafts;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\MessageBag;
use Illuminate\Validation\ValidationException;

/**
 * What every modal that edits data saves with: the member changes a draft and one "Save" writes all of it. Everything sent is checked
 * first, the errors of every part coming back together keyed by where they are (`entrances.2.name`), and only then written.
 *
 * A list is sent as the rows the modal holds (one with an id is changed, one without is added) and, under `removed.<list>`, the ids
 * the member took away. Only those are deleted: a row someone else added while the modal was open is left alone.
 */
abstract class DraftEditor
{
    protected MessageBag $errors;

    public function __construct(protected User $user)
    {
        $this->errors = new MessageBag;
    }

    protected function failIfErrors(): void
    {
        if ($this->errors->isNotEmpty()) {
            throw ValidationException::withMessages($this->errors->toArray());
        }
    }

    /** @return array<string, mixed>|null the valid data, or null when it is not (its errors are kept under the prefix) */
    protected function check(string $prefix, array $data, array $rules, array $messages = []): ?array
    {
        $validator = Validator::make($data, $rules, $messages);

        if ($validator->fails()) {
            foreach ($validator->errors()->messages() as $key => $list) {
                $this->errors->add($prefix === '' ? $key : "$prefix.$key", $list[0]);
            }

            return null;
        }

        return $validator->validated();
    }

    /**
     * Every row checked on its own (so the messages name the field, not the list), the errors keyed by the row's place.
     *
     * @return list<array<string, mixed>>|null
     */
    protected function rows(string $list, array $rows, array $rules, array $messages = []): ?array
    {
        $valid = [];
        foreach (array_values($rows) as $i => $row) {
            $valid[] = $this->check("$list.$i", is_array($row) ? $row : [], $rules, $messages);
        }

        return in_array(null, $valid, true) ? null : $valid;
    }

    /**
     * The ids taken away from a list; each must be one of the rows it may hold.
     *
     * @param  array<string, mixed>  $input
     * @param  Collection<int, string>|list<string>  $allowed
     * @return list<string>
     */
    protected function removed(array $input, string $list, Collection|array $allowed): array
    {
        $ids = array_values(array_filter((array) ($input['removed'][$list] ?? []), 'is_string'));

        if (array_diff($ids, collect($allowed)->all()) !== []) {
            $this->errors->add("removed.$list", __('validation.exists', ['attribute' => $list]));

            return [];
        }

        return $ids;
    }

    /**
     * Two rows may not have the same name: neither two the modal sends, nor one it sends and one it was not given (added elsewhere).
     *
     * @param  Collection<string, string>  $existing  id => name of the rows saved now
     * @param  list<string>  $removed
     */
    protected function distinct(string $list, ?array $rows, Collection $existing, array $removed, string $message): void
    {
        if ($rows === null) {
            return;
        }

        $key = fn (string $name) => mb_strtolower(trim($name));
        $sent = collect($rows)->pluck('id')->filter()->all();
        $seen = $existing->except([...$sent, ...$removed])->mapWithKeys(fn ($name) => [$key($name) => true])->all();

        foreach ($rows as $i => $row) {
            isset($seen[$key($row['name'])]) ? $this->errors->add("$list.$i.name", $message) : $seen[$key($row['name'])] = true;
        }
    }

    /**
     * Writes a list: the rows taken away are deleted, those with an id changed, the others added.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $removed
     */
    protected function sync($query, array $rows, array $removed, callable $create, ?callable $update = null): void
    {
        $update ??= $create;

        (clone $query)->whereIn('id', $removed)->get()->each->delete();

        foreach ($rows as $row) {
            $data = collect($row)->except('id')->all();
            filled($row['id'] ?? null) ? (clone $query)->findOrFail($row['id'])->update($update($data)) : $query->create($create($data));
        }
    }
}
