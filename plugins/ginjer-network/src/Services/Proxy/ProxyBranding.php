<?php

namespace Ginjer\Network\Services\Proxy;

use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use Ginjer\Network\Enums\MemberRole;
use Ginjer\Network\Models\Network;
use Ginjer\Network\Services\Ops\Console;
use Ginjer\Network\Services\VelocityConfig;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use RuntimeException;
use Throwable;

/**
 * The proxy's server-list message and icon. Velocity reads the message from `motd` in
 * velocity.toml (MiniMessage, one line) and the icon from server-icon.png in its folder; both are
 * read again by "/velocity reload" (checked in Velocity's source: reloadConfiguration validates the
 * new configuration, and validation loads the icon).
 */
class ProxyBranding
{
    public const ICON = 'server-icon.png';

    public const MAX_MOTD = 400;

    public const MAX_ICON_BYTES = 262144;

    public function __construct(private DaemonFileRepository $files) {}

    public static function proxy(Network $network): ?Server
    {
        return $network->loadMissing('members.server')->membersWithRole(MemberRole::Proxy)->first()?->server;
    }

    /** The message as written in velocity.toml, with "<newline>" as a real line break for editing. */
    public function motd(Server $proxy): ?string
    {
        try {
            $toml = (string) $this->files->setServer($proxy)->getContent('velocity.toml');
        } catch (FileNotFoundException) {
            return null;
        }

        return self::readMotd($toml);
    }

    /** @return ?string the top-level motd of a velocity.toml, or null when there is none */
    public static function readMotd(string $toml): ?string
    {
        foreach (explode("\n", $toml) as $line) {
            if (preg_match('/^\s*\[/', $line)) {
                break; // tables start here: motd is a top-level key
            }
            // the whole line must be the key and one string (and maybe a comment): anything left over is a broken file
            if (preg_match('/^motd\s*=\s*"((?:[^"\\\\]|\\\\.)*)"\s*(?:#.*)?$/', rtrim($line, "\r"), $m)) {
                return str_replace(['<newline>', '<br>'], "\n", stripcslashes($m[1]));
            }
            if (preg_match("/^motd\\s*=\\s*'([^']*)'\\s*(?:#.*)?$/", rtrim($line, "\r"), $m)) {
                return str_replace(['<newline>', '<br>'], "\n", $m[1]);
            }
        }

        return null;
    }

    /** @return list<string> why this message can't be written, empty when it can */
    public static function problems(string $motd): array
    {
        $problems = [];
        if (trim($motd) === '') {
            $problems[] = 'The message is empty.';
        }
        if (mb_strlen($motd) > self::MAX_MOTD) {
            $problems[] = 'Keep it under ' . self::MAX_MOTD . ' characters.';
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $motd)) {
            $problems[] = 'The message has control characters in it.';
        }
        if (substr_count($motd, "\n") > 1) {
            $problems[] = 'The server list shows two lines.';
        }

        return $problems;
    }

    public function setMotd(Network $network, string $motd): void
    {
        if ($network->maintenance) {
            throw new RuntimeException('Maintenance mode is on and has its own message in the server list, which is put back when it ends. Change this after maintenance.');
        }
        if (($problems = self::problems($motd)) !== []) {
            throw new RuntimeException($problems[0]);
        }
        $proxy = self::proxy($network) ?? throw new RuntimeException('This network has no proxy.');
        $toml = (string) $this->files->setServer($proxy)->getContent('velocity.toml');
        if (self::readMotd($toml) === null) {
            throw new RuntimeException('velocity.toml has no motd line to change.');
        }
        // a real line break can't live in a one-line TOML string: MiniMessage's own tag does the same
        $new = VelocityConfig::setTopLevel($toml, 'motd', str_replace(["\r\n", "\n"], '<newline>', trim($motd)));
        if (self::readMotd($new) !== trim($motd)) {
            throw new RuntimeException('The line was written but doesn\'t read back the same, so nothing was changed. Use the file manager for velocity.toml.');
        }
        $this->files->setServer($proxy)->putContent('velocity.toml.ginjer-old', $toml);
        $this->files->setServer($proxy)->putContent('velocity.toml', $new);
        $this->reload($proxy);
    }

    /** @return array{width: int, height: int}|null null when it isn't a 64x64 PNG */
    public static function checkIcon(string $bytes): ?array
    {
        if (strlen($bytes) > self::MAX_ICON_BYTES || !str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            return null;
        }
        $info = @getimagesizefromstring($bytes);

        return $info !== false && $info[0] === 64 && $info[1] === 64 && $info[2] === IMAGETYPE_PNG ? ['width' => 64, 'height' => 64] : null;
    }

    public function setIcon(Network $network, string $bytes): void
    {
        if (self::checkIcon($bytes) === null) {
            throw new RuntimeException('The icon must be a PNG, exactly 64 by 64 pixels (Minecraft shows nothing for other sizes), under ' . intdiv(self::MAX_ICON_BYTES, 1024) . ' KB.');
        }
        $proxy = self::proxy($network) ?? throw new RuntimeException('This network has no proxy.');
        try {
            $old = (string) $this->files->setServer($proxy)->getContent(self::ICON, self::MAX_ICON_BYTES);
            $this->files->setServer($proxy)->putContent(self::ICON . '.ginjer-old', $old);
        } catch (FileNotFoundException) {
            // no icon yet
        }
        $this->files->setServer($proxy)->putContent(self::ICON, $bytes);
        $this->reload($proxy);
    }

    private function reload(Server $proxy): void
    {
        try {
            Console::run($proxy, 'velocity reload');
        } catch (Throwable) {
            // not running: it reads both when it starts
        }
    }
}
