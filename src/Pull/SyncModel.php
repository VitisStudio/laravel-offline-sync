<?php

namespace VitisStudio\OfflineSync\Pull;

use Illuminate\Database\Eloquent\Model;
use LogicException;
use ReflectionClass;
use VitisStudio\OfflineSync\Attributes\SyncLoad;
use VitisStudio\OfflineSync\Drivers\SyncedTable;
use VitisStudio\OfflineSync\Drivers\TriggerState;
use VitisStudio\OfflineSync\Enums\LoadStrategy;
use VitisStudio\OfflineSync\Facades\OfflineSync;

/** One entry of config('offline-sync.models'), checked against the fail-closed rule. */
final readonly class SyncModel
{
    /**
     * @param  class-string<Model>  $class
     * @param  list<class-string>  $pullPipes
     * @param  list<class-string>  $pushPipes
     */
    public function __construct(public string $class, public array $pullPipes, public array $pushPipes = []) {}

    /** @param  array{pull?: list<class-string>, push?: list<class-string>}  $config */
    public static function fromConfig(string $class, array $config): self
    {
        return new self($class, array_values($config['pull'] ?? []), array_values($config['push'] ?? []));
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
            return ["{$this->class} has no current sync trigger, so its writes do not reach sync_changes with their groups. Run make:sync-fields for it and migrate."];
        }

        return [];
    }

    /**
     * Whether the model's writes reach sync_changes with their groups: its table has the trigger
     * that its `$sync` and `$syncGroups` compile to. A stale trigger logs the wrong fields or groups.
     */
    private function logsChanges(): bool
    {
        $model = new $this->class;

        try {
            $table = SyncedTable::of($model);
        } catch (LogicException) {
            return false;
        }

        return OfflineSync::driver($model->getConnectionName())->triggerState($table) === TriggerState::Current;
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

    /** The model's #[SyncLoad], from the nearest class that declares one, as a subclass inherits it. */
    public function load(): SyncLoad
    {
        for ($class = new ReflectionClass($this->class); $class !== false; $class = $class->getParentClass()) {
            if ($attribute = $class->getAttributes(SyncLoad::class)[0] ?? null) {
                return $attribute->newInstance();
            }
        }

        return new SyncLoad(LoadStrategy::Instant);
    }
}
