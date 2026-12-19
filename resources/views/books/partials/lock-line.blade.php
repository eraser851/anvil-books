{{--
    The books' state in one line: "The books are closed through March 31, 2026." and
    what that means here.
      through  the lock date (YYYY-MM-DD), or null: then nothing is drawn
      after    the words after the date (optional)
--}}
@use('Anvil\Ui\Icon')
@use('App\Http\Books\Figures')
@if ($through !== null)
    <p class="lock-line">{{ Icon::svg('lock') }}<span>The books are closed through <strong><time datetime="{{ $through }}">{{ Figures::words($through) }}</time></strong>.@if (($after ?? null) !== null) {{ $after }}@endif</span></p>
@endif
