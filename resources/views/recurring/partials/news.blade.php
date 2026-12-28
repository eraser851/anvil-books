{{--
    What was just done (a skip, a link, a schedule saved), or that the same form was sent already.
      news  again, words; or null
--}}
@if ($news !== null)
    <div class="notice {{ $news['again'] ? 'info' : 'success' }}" role="status"><strong>{{ $news['words'] }}</strong></div>
@endif
