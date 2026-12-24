{{--
    One sentence about what was just done on another page ("bank_news"), or nothing.
--}}
@if (session('bank_news') !== null)
    <div class="notice info" role="status"><p>{{ session('bank_news') }}</p></div>
@endif
