<?php

namespace VitisStudio\OfflineSync\Pull;

use Illuminate\Database\Eloquent\Model;
use VitisStudio\OfflineSync\Concerns\Syncable;

/** One entry of config('offline-sync.models'), checked against the fail-closed rule. */
final readonly class SyncModel
{
    /**
     * @param  class-string<Model>  $class
     * @param  list<class-string>  $pullPipes
     */
    public function __construct(public string $class, public array $pullPipes) {}

    /** @param  array{pull?: list<class-string>}  $config */
    public static function fromConfig(string $class, array $config): self
    {
        return new self($class, array_values($config['pull'] ?? []));
    }

    /**
     * Why the pull must refuse this model, empty when it may sync.
     *
     * @return list<string>
     */
    public function problems(): array
    {
        if (! is_subclass_of($this->class, Model::class)) {
            return ["{$this->class} is not an Eloquent model."];
        }

        if (! $this->logsChanges()) {
            return ["{$this->class} has no syncGroups() and does not use ".Syncable::class.', so its writes never reach sync_changes with their groups.'];
        }

        return [];
    }

    /**
     * Whether the model's writes reach sync_changes with their groups. The one place that knows
     * how the log is written, so a log written by database triggers swaps only this check.
     */
    private function logsChanges(): bool
    {
        return in_array(Syncable::class, class_uses_recursive($this->class));
    }

    public function table(): string
    {
        return (new $this->class)->getTable();
    }

    /** @return list<string> */
    public function fields(): array
    {
        return array_keys((new $this->class)->syncFields());
    }
}
