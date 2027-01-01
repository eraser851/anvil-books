{{--
    The search box of the top line: a plain form, so it works without JavaScript.
      search  Anvil\Ui\TopSearch
--}}
@use('Anvil\Ui\Icon')
<form class="top-search" role="search" method="get" action="{{ $search->action }}">
    <label class="visually-hidden" for="top-q">{{ $search->label }}</label>
    <input type="search" id="top-q" name="q" autocomplete="off" placeholder="{{ $search->label }}">
    <button type="submit" class="icon-button">{{ Icon::svg('search') }}<span class="visually-hidden">Search</span></button>
</form>
