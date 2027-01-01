{{--
    The first thing on Home, once, after a forgotten password was reset (see
    Anvil\Platform\Password\ResetNotice).

      reset  when and how ("March 29, 2028 at 9:14 AM, on this computer, from the menu"), or null
--}}
@if ($reset !== null)
    <div class="notice warning" role="status">
        <strong>Your password was reset.</strong>
        On {{ $reset }}. If that was not you, change it now. <a href="{{ route('security.edit') }}">Change your password</a>
    </div>
@endif
