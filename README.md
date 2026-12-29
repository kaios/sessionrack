# SessionRack

A searchable list of your Claude Code sessions, on your own web server. Find a session by name, folder, date or ID, copy its resume command, and pick up where you left off on the computer it ran on.

![SessionRack showing a list of saved sessions grouped by month](screenshot.png)

- Search as you type, including dates and times: `chess`, `december 29`, `2026-12`, `9:31 pm`
- One-click copy of the full command, including `cd` to the right project folder
- Optional: Claude Code adds each session by itself when it ends
- Personal accounts, each with a private list. Passwords are optional
- Share a session with your team, with handoff notes so someone else can take over
- One SQLite file. No database server, build step or outside services

SessionRack is an unofficial project. It is not made by, affiliated with or endorsed by Anthropic.

> **Use at your own risk.** SessionRack comes with no warranty. The author is not responsible for any data that is compromised, leaked, lost or stolen while using this web app, or for any other damage. See [Disclaimer](#disclaimer).

## Install

### Debian or Ubuntu with Apache

```sh
sudo git clone https://github.com/kaios/sessionrack.git /var/www/sessionrack
cd /var/www/sessionrack
sudo ./install.sh
```

The installer asks for:

| Question | If you leave it blank |
| --- | --- |
| Hostname | Answers on any address this server has |
| Port | 80 |
| Username | Asks again |
| Password | The account has no password |

With hostname and port both blank, SessionRack appears at `/sessionrack` beside whatever the server already hosts. Otherwise it gets its own Apache site. Run the installer again to change the hostname or port, and update `hostname` in `config.php` to match.

### Any other web server

You need PHP 8.1 or newer with `pdo_sqlite`.

1. Put the files somewhere outside your existing web root.
2. Point the web server at the `public` folder only.
3. Make the `data` folder writable by the user PHP runs as, and nobody else.
4. Copy `config.sample.php` to `config.php` and set `hostname`.
5. Make an account as that same user: `sudo -u www-data php bin/sessionrack add yourname`

## Accounts and passwords

Run these in the SessionRack folder:

```sh
sudo -u www-data php bin/sessionrack add alex        # make an account
sudo -u www-data php bin/sessionrack password alex   # change or remove a password
sudo -u www-data php bin/sessionrack delete alex     # delete an account and its sessions
sudo -u www-data php bin/sessionrack list
```

Leave the password blank for no password. If the only account has none, SessionRack opens with no login page. Once there are more accounts, everyone picks theirs by username. **Anyone who can reach the site can use an account without a password**, so only do that on a network you trust.

People can change their own password under **Account** at the bottom of the page.

## Hand work to someone else

Sessions are private until you share them. Choose **Edit** on a session, write **Handoff notes** (what's done, what's left, where the code is), and tick **Share with everyone who has an account here**.

- Everyone with an account on your SessionRack sees shared sessions and can update the notes. That includes accounts without a password.
- Only the owner can rename, stop sharing or delete a session.
- Notes are plain text and are not encrypted. Keep passwords and keys out of them.

**Sharing does not copy the conversation.** Claude Code keeps each conversation on the computer it ran on, so the resume command only works there, under the same user account. On another computer, start a new session from the notes.

## Keep sessions from expiring

Claude Code deletes conversations after 30 days by default. SessionRack will still list them, but they can't be resumed. To keep them longer, set the number of days in `~/.claude/settings.json` on each computer that runs Claude Code:

```json
{ "cleanupPeriodDays": 365 }
```

## Save sessions automatically

1. In SessionRack, open **Account** and choose **Make a token**.
2. On the computer that runs Claude Code, save the lines it shows as `~/.config/sessionrack.curl`, then run `chmod 600 ~/.config/sessionrack.curl`.
3. Add this to `~/.claude/settings.json`:

```json
{
  "hooks": {
    "SessionEnd": [
      {
        "hooks": [
          {
            "type": "command",
            "command": "curl -fsS -m 5 -K ~/.config/sessionrack.curl -d @- > /dev/null",
            "timeout": 10
          }
        ]
      }
    ]
  }
}
```

New sessions are named after their folder. Rename them whenever you like: a session that is already listed is left alone. SessionRack stores only the session ID and folder, never your conversation. The token can add sessions but can't read, change or delete them. New sessions are always private.

## Security

- Put it behind HTTPS if it is reachable from the internet. With Apache: `sudo apt install certbot python3-certbot-apache && sudo certbot --apache`
- Passwords are stored as hashes, and login and hook tokens are too. After 10 wrong passwords, an address has to wait 15 minutes.
- Resume commands are built from a checked session ID and a quoted folder. Entries can't contain any other command.
- Set `hostname` in `config.php`, especially if you use an account without a password.
- The database is not encrypted. Anyone with root on the server can read it.

Found a security problem? Please report it privately through the repository's **Security** tab if that is available, and leave the details out of public issues.

## Back up, update, remove

- **Back up:** copy `data/sessionrack.sqlite`.
- **Update:** `sudo git pull` in the SessionRack folder.
- **Remove:** `sudo a2dissite sessionrack; sudo a2disconf sessionrack; sudo systemctl reload apache2`, then delete the folder.

## Disclaimer

SessionRack is provided "as is", without warranty of any kind. You are responsible for how you install, secure and back it up. To the extent the law allows, the author and contributors are not liable for any data that is compromised, leaked, lost or stolen, or for any other damage, arising from using this software. Sections 15 and 16 of the [license](LICENSE) have the full terms.

## License

Copyright (C) 2026 kaios

SessionRack is free software: you can redistribute it and modify it under the terms of the [GNU General Public License](LICENSE), version 3 or (at your option) any later version.
