{{--
    The answers so far, for the next step (App\Http\Banking\ImportForm::hidden()).
      form     App\Http\Banking\ImportForm
      without  the names of those the form asks itself (optional)
--}}
@foreach ($form->hidden($without ?? []) as $hiddenName => $hiddenValue)
    <input type="hidden" name="{{ $hiddenName }}" value="{{ $hiddenValue }}">
@endforeach
