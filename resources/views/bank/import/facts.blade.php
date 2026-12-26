{{--
    Which file a step is about: "checking-aug-a.csv, 9 KB, for 1010 Checking. Nothing is brought in yet."
      file     App\Banking\WaitingFile
      account  App\Models\LedgerAccount
--}}
@use('App\Http\Banking\BankPages')
@use('App\Http\Books\Figures')
@use('App\Support\BooksIcons')
<p class="lock-line">{{ BooksIcons::svg('bank') }}<span><strong>{{ $file->name }}</strong>, {{ Figures::fileSize(strlen($file->bytes)) }}, for {{ BankPages::account($account) }}. Nothing is brought in yet.</span></p>
