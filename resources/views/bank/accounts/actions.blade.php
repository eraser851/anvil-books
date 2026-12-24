{{--
    What can be done for an account, beside its name. "Reconcile" joins them with its pages (part C of the screens).
      account  App\Models\LedgerAccount
--}}
@can('reconcile-bank')
    <a class="button primary" href="{{ route('bank.import', ['account' => $account->id]) }}">Import a file</a>
    <a class="button secondary" href="{{ route('bank.lines.create', ['account' => $account->id]) }}">Type a line</a>
@endcan
