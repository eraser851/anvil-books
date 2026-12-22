{{--
    The receipts to keep with an expense, chosen on the last step (App\Http\Expenses\ExpenseQuestion).
      problems  App\Http\Books\Problems: why the files chosen before were not kept
--}}
<div class="field receipt-field"><label for="x-files">Receipts to keep with it</label><input type="file" id="x-files" name="receipts[]" multiple accept=".pdf,.jpg,.jpeg,.png,.webp" {!! $problems->attributesWithHelp('x-files') !!}><p class="help" id="x-files-help">@if ($problems->field('x-files') !== null)<strong>{{ 'Choose the files again: a browser can\'t keep them after a refusal.' }}</strong> Everything else is as you typed it. @endif{{ 'Optional: PDF, JPEG, PNG or WebP files, up to 10 receipts and 10 MB in all; more can be added on its page. A picture is drawn again before it is kept, so a phone photo\'s location and camera details are dropped.' }}</p>@include('books.partials.field-error', ['id' => 'x-files'])</div>
