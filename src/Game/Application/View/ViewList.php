<?php

declare(strict_types=1);

namespace App\Game\Application\View;

use ArrayIterator;
use Countable;
use IteratorAggregate;
use Traversable;

/**
 * The players or teams of a {@see GameView}, with what templates call on the collections of the legacy models.
 *
 * @template T of object
 * @implements IteratorAggregate<int,T>
 */
final readonly class ViewList implements Countable, IteratorAggregate
{
    /** @param list<T> $items */
    public function __construct(private array $items) {
    }

    /** @return list<T> */
    public function getAll(): array {
        return $this->items;
    }

    /** @return T|null */
    public function first(): ?object {
        return $this->items[0] ?? null;
    }

    /** @return T|null */
    public function last(): ?object {
        return $this->items === [] ? null : $this->items[count($this->items) - 1];
    }

    public function count(): int {
        return count($this->items);
    }

    /** @return Traversable<int,T> */
    public function getIterator(): Traversable {
        return new ArrayIterator($this->items);
    }
}
