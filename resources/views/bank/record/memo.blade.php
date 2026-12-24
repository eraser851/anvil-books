{{--
    The memo, which starts as the bank's words.
      id    the field's id
      memo  as typed
--}}
<div class="field span-2"><label for="{{ $id }}">Memo</label><textarea id="{{ $id }}" name="memo" rows="2" maxlength="500" {!! $problems->attributesWithHelp($id) !!}>{{ $memo }}</textarea><p class="help" id="{{ $id }}-help">The bank wrote: {{ App\Http\Banking\BankPages::words($line) }}</p>@include('books.partials.field-error', ['id' => $id])</div>
