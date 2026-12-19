{{--
    Who is signed in, at the rail's foot (and in the phone's menu): a round initial,
    the name, then a quiet line or two under it.
      person   the signed-in account
      initial  the first letter of the name
      role     a word under the name ("Owner"), or null
      status   the platform's quiet line (the backup line; see sidebar-status), or null
--}}
<div class="user-card">
    <span class="avatar" aria-hidden="true">{{ $initial }}</span>
    <div class="user-text">
        <p class="signed-in"><span class="visually-hidden">Signed in as </span>{{ $person->name }}</p>
        @if (($role ?? null) !== null)
            <p class="user-role">{{ $role }}</p>
        @endif
        @if (($status ?? null) !== null)
            @include('anvil-ui::partials.sidebar-status', ['status' => $status])
        @endif
    </div>
</div>
