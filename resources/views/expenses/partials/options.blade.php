{{--
    A list's accounts, grouped by what kind of account each is (App\Http\Expenses\ExpenseChoices).
      groups  list of label, options (list of [id, words])
      chosen  the id chosen, as text
--}}
@foreach ($groups as $group)
    <optgroup label="{{ $group['label'] }}">
        @foreach ($group['options'] as [$id, $label])
            <option value="{{ $id }}" @selected((string) $id === $chosen)>{{ $label }}</option>
        @endforeach
    </optgroup>
@endforeach
