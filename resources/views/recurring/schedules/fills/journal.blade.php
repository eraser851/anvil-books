{{--
    What a journal entry schedule fills in (mockups/books-0.12, schedule-journal), as the entry's
    form draws it; the page script that keeps an entry's lines (resources/js/journal-lines.js) keeps these.
      form    App\Http\Books\EntryForm; accounts, contacts, totals
      inAll   times, each, all (Money): what all its times come to; or null
--}}
@use('Anvil\Ui\Icon')
<div class="entry-head">
    <div class="field"><span class="field-label">Date</span><div class="readonly-value">The date due</div></div>
    <div class="field"><label for="entry-memo">Memo</label><textarea id="entry-memo" name="memo" rows="2" maxlength="500" {!! $problems->attributes('entry-memo') !!}>{{ $form->memo }}</textarea>@include('books.partials.field-error', ['id' => 'entry-memo'])</div>
</div>
<p class="help">Not kept here: a date in "Reverse on". You can give each draft one by hand, before you post it.</p>
@include('books.partials.entry-lines')
<div class="lines-actions">
    <button type="submit" class="button secondary small" name="action" value="add" data-add-line>{{ Icon::svg('plus') }}<span>Add a line</span></button>
    <button type="submit" class="button secondary small" name="action" value="totals" data-update-totals>Update totals</button>
</div>
@include('books.partials.balance-bar')
@if ($inAll !== null)
    <p class="server-note">{{ $inAll['times'] }} {{ $inAll['times'] === 1 ? 'time' : 'times' }} {{ $inAll['each']->format() }} is {{ $inAll['all']->format() }} in all.</p>
@endif
