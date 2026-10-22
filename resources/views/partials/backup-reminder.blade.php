{{--
    The owner's reminder about backups, on the home page. Shown only to the owner
    (see HomeController), and only while there is something to do:

      reminder  "no-key": nothing seals backups yet, so none is being made;
                "save-copy": the key file this app made has no confirmed copy
                somewhere other than this computer. "I have saved a copy" makes it
                go away.
--}}
@if ($reminder === 'save-copy')
    <div class="notice warning" role="status">
        <strong>Save a copy of your backup key</strong>
        <p>Your backups can be opened only with the key file on this computer. If the computer is lost and the key is lost with it, no one can open your backups, including you. Keep a copy somewhere else, such as a password manager or a drive you keep elsewhere.</p>
        <div class="cluster">
            <a class="button primary" href="{{ route('backups.show') }}#key-copy">Save a copy of the key</a>
            <form method="post" action="{{ route('backups.key.saved') }}">
                @csrf
                <input type="hidden" name="back" value="home">
                <button type="submit" class="button secondary">I have saved a copy</button>
            </form>
        </div>
    </div>
@elseif ($reminder === 'no-key')
    <div class="notice warning" role="status">
        <strong>Backups are not set up yet</strong>
        <p>No backup is being made, because there is no backup key. Create one on the Backups page, and save a copy of it somewhere other than this computer.</p>
        <div class="cluster">
            <a class="button primary" href="{{ route('backups.show') }}#key-title">Set up backups</a>
        </div>
    </div>
@endif
