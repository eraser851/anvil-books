@extends('anvil-ui::layouts.app')

{{--
    Taking a receipt off its document (ReceiptsController; no sheet shows it): the question, with an
    optional reason, and one button that does it.
      document  App\Models\Expense or App\Models\Transfer
      receipt   App\Models\Receipt
      kind      "PDF", "JPEG"
      reason    as typed
      key       the form's request key
      action    where the answer is sent
      back      the document's page
      problems  App\Http\Books\Problems
--}}

@use('App\Expenses\Receipts')

@section('title', "Remove {$receipt->name}?")
@section('eyebrow', $document->label())
@section('heading', "Remove {$receipt->name}?")

@section('content')
    <div class="stack-lg">
        @include('books.partials.problems', ['title' => 'The receipt wasn\'t removed.'])
        <form method="post" action="{{ $action }}" class="panel" novalidate aria-label="Remove the receipt">
            @csrf
            <input type="hidden" name="key" value="{{ $key }}">
            <ul class="defs">
                <li>{{ $document->label() }} no longer shows it, and it can't be opened from Anvil Books any more. {{ $document->label() }} itself does not change.</li>
                <li>{{ $document->label() }} says that it was taken off, when, by whom and the reason.</li>
                <li>Nothing is erased: its file stays in the data folder and in every backup.</li>
                <li><strong>It can't be put back. The same file can be added again.</strong></li>
            </ul>
            <div class="form-grid after-text">
                <div class="field span-all"><label for="rr-reason">Reason</label><input id="rr-reason" name="reason" maxlength="{{ Receipts::REASON_LIMIT }}" autocomplete="off" value="{{ $reason }}" {!! $problems->attributesWithHelp('rr-reason') !!}><p class="help" id="rr-reason-help">Optional: the wrong file, for example.</p>@include('books.partials.field-error', ['id' => 'rr-reason'])</div>
            </div>
            <div class="cluster form-actions">
                <button type="submit" class="button primary" name="step" value="confirm">Remove the receipt</button>
                <a class="button secondary" href="{{ $back }}">Cancel</a>
            </div>
        </form>
    </div>
@endsection
