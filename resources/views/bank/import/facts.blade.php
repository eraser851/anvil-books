{{--
    Which file a step is about: "checking-aug-a.csv, 412 bytes, for 1010 Checking. Nothing is brought in yet."
      file     App\Banking\WaitingFile
      account  App\Models\LedgerAccount
--}}
@use('App\Http\Banking\BankPages')
@use('App\Support\BooksIcons')
<p class="lock-line">{{ BooksIcons::svg('bank') }}<span><strong>{{ $file->name }}</strong>, {{ number_format(strlen($file->bytes)) }} bytes, for {{ BankPages::account($account) }}. Nothing is brought in yet.</span></p>
