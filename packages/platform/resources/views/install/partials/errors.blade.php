{{--
    A summary of everything that needs fixing, above the form. Each message links to its
    field, which repeats it (see anvil-ui::partials.error-summary).
      fields  error key => field id, for the fields not named "field-<key>" (optional)
--}}
@include('anvil-ui::partials.error-summary', ['fields' => $fields ?? []])
