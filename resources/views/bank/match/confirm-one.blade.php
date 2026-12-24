{{--
    One suggestion confirmed as it stands: a button that sends its lines (MatchesController@store; the mockups' answer 7, no question).
      account  App\Models\LedgerAccount
      form     App\Http\Banking\MatchForm
      button   the button's words
      bank     the App\Models\BankLine it is about, for who can't see them beside it
--}}
<form method="post" action="{{ route('bank.match.store', $account) }}">@csrf
    @include('bank.match.hidden', ['fields' => $form->hidden()])
    <button type="submit" class="button secondary small" name="action" value="match">{{ $button }}<span class="visually-hidden">{{ App\Http\Banking\BankPages::which(...$bank) }}</span></button>
</form>
