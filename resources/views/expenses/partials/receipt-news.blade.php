{{--
    What just happened to a receipt, on its document's page (ReceiptsController; mockups/books-0.8,
    BM159 and BM162).
      session receipt_news  title, words, done: whether anything was changed
--}}
@if (session('receipt_news') !== null)
    <div class="notice {{ session('receipt_news')['done'] ? 'success' : 'info' }}" role="status"><strong>{{ session('receipt_news')['title'] }}</strong> {{ session('receipt_news')['words'] }}</div>
@endif
