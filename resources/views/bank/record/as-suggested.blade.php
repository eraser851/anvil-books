{{--
    "Record it": what a rule suggests for a line, sent as it is drawn; one question follows (RecordingsController@store).
      account  App\Models\LedgerAccount
      line     App\Models\BankLine
      says     App\Banking\SuggestedRecording
--}}
@use('App\Http\Banking\RecordForm')
<form method="post" action="{{ route('bank.record.store', [$line, $says->kind->value]) }}">@csrf
    @include('bank.match.hidden', ['fields' => array_map(null, array_keys($hidden = RecordForm::start($line, $account, $says->kind, $says->attempt, $says->ruleId, $says->fields)->hidden()), $hidden)])
    <button type="submit" class="button secondary small" name="action" value="record">Record it<span class="visually-hidden">{{ App\Http\Banking\BankPages::which($line) }}</span></button>
</form>
