<?php

namespace Ginjer\Network\Services\Plugins;

use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use Ginjer\Network\Enums\MemberRole;
use Ginjer\Network\Models\Network;
use Ginjer\Network\Models\NetworkMember;
use Ginjer\Network\Models\OptimizerBackup;
use Ginjer\Network\Services\Activity\NetworkLog;
use Ginjer\Network\Services\NetworkPlugins;
use Ginjer\Network\Services\Ops\ConfigSync;
use Ginjer\Network\Services\PluginSwitch;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use RuntimeException;
use Throwable;

/**
 * What the plugin advisor does when you press a button: switch a plugin off or on, change one
 * setting. Every action looks at the server's files as they are now (not at the advisor's last
 * look), and changes take effect after a restart.
 */
class PluginActions
{
    public function __construct(
        private DaemonFileRepository $files,
        private PluginSwitch $switch,
        private NetworkPlugins $networkPlugins,
        private ServerAdvisor $advisor,
    ) {}

    public static function network(Server $server): ?Network
    {
        return NetworkMember::with('network')->where('server_id', $server->id)->first()?->network;
    }

    /**
     * Switches a plugin off or on: here, or on every shard of the network.
     *
     * @return array{changed: int, failed: list<string>}
     */
    public function switch(Server $server, string $file, bool $enabled, bool $everyShard = false): array
    {
        $inventory = $this->advisor->inventory($server);
        if (!$enabled && ($reason = Advisor::blockedReason($inventory, $this->onFile($file))) !== null) {
            throw new RuntimeException($reason);
        }
        $network = $everyShard ? self::network($server) : null;
        if ($network !== null) {
            // on every shard: a shard where it's needed by something else is left as it is
            $result = $this->networkPlugins->set($network, $this->onFile($file), $enabled);
            NetworkLog::record($network, 'plugins', $this->label($file) . ($enabled ? ' switched on' : ' switched off') . " on {$result['changed']} shard(s)", 'From the plugin advisor.');
            ServerAdvisor::forget($server);

            return ['changed' => $result['changed'], 'failed' => $result['failed']];
        }
        $this->switch->set($server, $file, $enabled); // the file as it is on disk now
        if ($network = self::network($server)) {
            NetworkLog::record($network, 'plugins', $this->label($file) . ($enabled ? ' switched on' : ' switched off') . " on {$server->name}", 'From the plugin advisor.');
        }
        ServerAdvisor::forget($server);

        return ['changed' => 1, 'failed' => []];
    }

    /**
     * Changes one setting of a plugin's config. On every shard when asked: if Config sync keeps
     * the file the same everywhere, it's changed on the sync's source shard and synced, because
     * the next sync would put the old value back otherwise.
     *
     * @return array{changed: list<string>, skipped: list<string>, note: ?string}
     */
    public function setSetting(Server $server, string $path, string $key, string $value, bool $everyShard, ?int $userId): array
    {
        if (($problems = SettingEdit::fileProblems($path)) !== []) {
            throw new RuntimeException($problems[0]);
        }
        $network = $everyShard ? self::network($server) : null;
        $targets = [$server];
        $note = null;
        if ($network !== null) {
            $shards = $network->loadMissing('members.server')->membersWithRole(MemberRole::Shard)->map->server->all();
            if (ConfigSync::covers($network, $path)) {
                $source = ConfigSync::source($network) ?? $server;
                $targets = [$source];
                $note = 'Config sync keeps this file the same on every shard, so it was changed on ' . $source->name . ' and synced to the others.';
            } else {
                $targets = $shards;
            }
        }

        $changed = [];
        $skipped = [];
        foreach ($targets as $target) {
            try {
                $content = (string) $this->files->setServer($target)->getContent($path, ServerAdvisor::MAX_CONFIG * 8);
            } catch (FileNotFoundException) {
                $skipped[] = "{$target->name}: no such file";

                continue;
            } catch (Throwable $exception) {
                $skipped[] = "{$target->name}: " . $exception->getMessage();

                continue;
            }
            $edit = SettingEdit::apply($content, $key, $value);
            if (!$edit['ok']) {
                if (count($targets) === 1) {
                    throw new RuntimeException($edit['note']);
                }
                $skipped[] = "{$target->name}: {$edit['note']}";

                continue;
            }
            if ($edit['old'] === $edit['new']) {
                continue; // already that value
            }
            OptimizerBackup::create(['server_id' => $target->id, 'user_id' => $userId, 'profile' => 'setting', 'changes' => ["$path $key: {$edit['old']} -> {$edit['new']}"], 'files' => [$path => $content], 'startup' => null]);
            $this->files->setServer($target)->putContent($path, $edit['content']);
            $changed[] = $target->name;
        }
        if ($network !== null && ConfigSync::covers($network, $path) && $changed !== []) {
            $sync = app(ConfigSync::class)->sync($network);
            if ($sync['failed'] !== []) {
                $skipped = [...$skipped, ...$sync['failed']];
            }
        }
        if ($changed !== [] && ($net = self::network($server))) {
            NetworkLog::record($net, 'settings', "$key changed in $path", implode(', ', $changed) . ($note ? " ($note)" : ''), 'info', $userId);
        }
        ServerAdvisor::forget($server);

        return ['changed' => $changed, 'skipped' => $skipped, 'note' => $note];
    }

    /** The jar's file name when it's switched on (the advisor lists files as they are now). */
    private function onFile(string $file): string
    {
        return preg_replace('/' . preg_quote(PluginSwitch::OFF, '/') . '$/i', '', $file);
    }

    private function label(string $file): string
    {
        return preg_replace('/\.jar(' . preg_quote(PluginSwitch::OFF, '/') . ')?$/i', '', $file);
    }
}
