<?php

namespace VitisStudio\OfflineSync\Pull;

/** The synced models of config('offline-sync.models'), keyed by table. */
final class SyncModels
{
    /** @param  array<string, SyncModel>  $byTable */
    private function __construct(private readonly array $byTable) {}

    /**
     * Fails closed: one configured model that breaks a rule refuses the whole registry, so a
     * pull answers 5xx and keeps the client's cursor rather than skip past that model's changes.
     *
     * @throws UnsyncableModel
     */
    public static function fromConfig(): self
    {
        $byTable = [];

        foreach (self::configured() as $model) {
            if ($problems = $model->problems()) {
                throw new UnsyncableModel($problems);
            }

            $byTable[$model->table()] = $model;
        }

        return new self($byTable);
    }

    /** @return list<SyncModel> */
    public static function configured(): array
    {
        $models = [];

        foreach (config('offline-sync.models', []) as $class => $config) {
            $models[] = SyncModel::fromConfig($class, $config ?? []);
        }

        return $models;
    }

    /** @return list<string> */
    public function tables(): array
    {
        return array_keys($this->byTable);
    }

    public function forTable(string $table): SyncModel
    {
        return $this->byTable[$table];
    }

    public function find(string $table): ?SyncModel
    {
        return $this->byTable[$table] ?? null;
    }
}
