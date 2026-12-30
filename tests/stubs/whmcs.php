<?php

/*
 * This file is part of Elpan software.
 *
 * (c) PT Elpan Solusi Digital <https://elpan.io>
 *
 * For the full copyright and license information, please view the LICENSE file
 * that was distributed with this source code.
 */

/*
 * What the module uses of WHMCS, faked for the tests and declared for
 * PHPStan: Capsule (an in-memory table store: the module reads and writes
 * tblhosting, reads tblemailtemplates and, for the usage import, a
 * product's type in tblproducts; for the top-ups it reads tblhostingaddons
 * and tbladdons, and makes and writes mod_elpan_builder_topups, whose
 * primary key the fake keeps), the schema builder, the session, localAPI,
 * logModuleCall, logActivity and add_hook. The fakes record what the
 * module asked for.
 */

declare(strict_types=1);

namespace WHMCS\Database {
    final class Capsule
    {
        /** @var array<string, list<object>> */
        public static array $tables = [];

        /** @var array<string, string> table => its primary key's column */
        public static array $primaryKeys = [];

        public static function table(string $name): Builder
        {
            return new Builder($name);
        }

        public static function schema(): \Illuminate\Database\Schema\Builder
        {
            return new \Illuminate\Database\Schema\Builder();
        }

        public static function raw(string $expression): Expression
        {
            return new Expression($expression);
        }
    }

    final class Expression
    {
        public function __construct(public readonly string $expression) {}
    }

    final class Builder
    {
        /** @var list<callable(object): bool> */
        private array $filters = [];

        public function __construct(private readonly string $table) {}

        public function where(string $column, mixed $operator, mixed $value = null): self
        {
            if (\func_num_args() === 2) {
                [$operator, $value] = ['=', $operator];
            }

            $this->filters[] = static fn (object $row): bool => match ($operator) {
                '=' => ($row->{$column} ?? null) == $value,
                '!=' => ($row->{$column} ?? null) != $value,
                default => throw new \LogicException('No operator ' . (\is_string($operator) ? $operator : '?')),
            };

            return $this;
        }

        /**
         * @param list<mixed> $values
         */
        public function whereIn(string $column, array $values): self
        {
            $this->filters[] = static fn (object $row): bool => \in_array($row->{$column} ?? null, $values, false);

            return $this;
        }

        /**
         * @param list<string> $columns
         *
         * @return list<object>
         */
        public function get(array $columns = ['*']): array
        {
            return array_values(array_filter(Capsule::$tables[$this->table] ?? [], fn (object $row): bool => $this->matches($row)));
        }

        public function exists(): bool
        {
            return $this->get() !== [];
        }

        /**
         * A row; a duplicate of the table's primary key is refused, as the
         * database refuses it.
         *
         * @param array<string, mixed> $values
         */
        public function insert(array $values): bool
        {
            $key = Capsule::$primaryKeys[$this->table] ?? null;

            foreach (Capsule::$tables[$this->table] ?? [] as $row) {
                if ($key !== null && ($row->{$key} ?? null) == ($values[$key] ?? null)) {
                    throw new \RuntimeException('Duplicate entry for key PRIMARY');
                }
            }

            Capsule::$tables[$this->table][] = (object) $values;

            return true;
        }

        public function delete(): int
        {
            $kept = array_values(array_filter(Capsule::$tables[$this->table] ?? [], fn (object $row): bool => !$this->matches($row)));
            $count = \count(Capsule::$tables[$this->table] ?? []) - \count($kept);
            Capsule::$tables[$this->table] = $kept;

            return $count;
        }

        /**
         * @param array<string, mixed> $values
         */
        public function update(array $values): int
        {
            $count = 0;

            foreach (Capsule::$tables[$this->table] ?? [] as $row) {
                if ($this->matches($row)) {
                    foreach ($values as $column => $value) {
                        $row->{$column} = $value instanceof Expression ? $value->expression : $value;
                    }

                    ++$count;
                }
            }

            return $count;
        }

        private function matches(object $row): bool
        {
            foreach ($this->filters as $filter) {
                if (!$filter($row)) {
                    return false;
                }
            }

            return true;
        }
    }
}

namespace Illuminate\Database\Schema {
    use WHMCS\Database\Capsule;

    final class Builder
    {
        public function hasTable(string $table): bool
        {
            return \array_key_exists($table, Capsule::$tables);
        }

        /**
         * @param callable(Blueprint): void $callback
         */
        public function create(string $table, callable $callback): void
        {
            $callback(new Blueprint($table));
            Capsule::$tables[$table] = [];
        }
    }

    final class Blueprint
    {
        public function __construct(public readonly string $table) {}

        public function unsignedInteger(string $column): ColumnDefinition
        {
            return new ColumnDefinition($this->table, $column);
        }

        public function unsignedBigInteger(string $column): ColumnDefinition
        {
            return new ColumnDefinition($this->table, $column);
        }

        public function string(string $column, int $length = 255): ColumnDefinition
        {
            return new ColumnDefinition($this->table, $column);
        }

        public function timestamp(string $column): ColumnDefinition
        {
            return new ColumnDefinition($this->table, $column);
        }
    }

    final class ColumnDefinition
    {
        public function __construct(private readonly string $table, private readonly string $column) {}

        public function primary(): self
        {
            Capsule::$primaryKeys[$this->table] = $this->column;

            return $this;
        }

        public function nullable(): self
        {
            return $this;
        }
    }
}

namespace WHMCS {
    final class Session
    {
        /** @var array<string, mixed> */
        public static array $values = [];

        public static function get(string $key): mixed
        {
            return self::$values[$key] ?? null;
        }
    }
}

namespace {
    final class WhmcsFake
    {
        /** @var list<array{string, array<string, mixed>}> */
        public static array $apiCalls = [];

        /** @var array<string, mixed> */
        public static array $apiResult = ['result' => 'success'];

        /** @var list<list<mixed>> */
        public static array $log = [];

        /** @var list<string> */
        public static array $activity = [];

        /** @var array<string, list<callable>> hook point => its functions */
        public static array $hooks = [];

        /**
         * What localAPI runs for a command instead of answering $apiResult.
         *
         * @var array<string, callable(array<string, mixed>): array<string, mixed>>
         */
        public static array $commands = [];

        public static function reset(): void
        {
            self::$apiCalls = [];
            self::$apiResult = ['result' => 'success'];
            self::$log = [];
            self::$activity = [];
            self::$commands = [];
            \WHMCS\Database\Capsule::$tables = [];
            \WHMCS\Database\Capsule::$primaryKeys = [];
            \WHMCS\Session::$values = [];
        }
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    function localAPI(string $command, array $data, string $adminUser = ''): array
    {
        WhmcsFake::$apiCalls[] = [$command, $data];

        if (isset(WhmcsFake::$commands[$command])) {
            return (WhmcsFake::$commands[$command])($data);
        }

        return WhmcsFake::$apiResult;
    }

    function logActivity(string $description, int $userId = 0): void
    {
        WhmcsFake::$activity[] = $description;
    }

    function add_hook(string $hookPoint, int $priority, callable $function): void
    {
        WhmcsFake::$hooks[$hookPoint][] = $function;
    }

    /**
     * @param list<string> $replace
     */
    function logModuleCall(string $module, string $action, mixed $request, mixed $response, mixed $processed = '', array $replace = []): void
    {
        WhmcsFake::$log[] = [$module, $action, $request, $response, $processed, $replace];
    }
}
