<?php

namespace App\Support;

use Closure;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Sorting, search and paging for the web's shared list table
 * (`web/src/components/data-table`), taken over from glad-lead-system.
 *
 * A list endpoint answers in pages only when the table asks — when the
 * request carries `page`. Without it the endpoint keeps returning its whole
 * list, which the pickers and dialogs that need everyone still rely on.
 *
 * Each list declares which columns can be sorted; anything else is refused
 * with a 422, never put into SQL.
 */
final class TableQuery
{
    public const PER_PAGE = 25;

    /** Whether the request is the table asking for a page. */
    public static function wanted(Request $request): bool
    {
        return $request->has('page');
    }

    /**
     * Validation rules for `sort`, `dir`, `q` and `page`.
     *
     * @param  list<string>  $sortable
     * @return array<string, array<int, mixed>>
     */
    public static function rules(array $sortable): array
    {
        return [
            'sort' => ['nullable', 'string', Rule::in($sortable)],
            'dir' => ['nullable', 'string', Rule::in(['asc', 'desc'])],
            'q' => ['nullable', 'string', 'max:200'],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /**
     * Narrow the query to rows where any of `$columns` contains the search,
     * case-insensitive. A column is a plain column of the query's own table,
     * or a closure taking the query and the LIKE pattern, for relations.
     *
     * @template TBuilder of BuilderContract
     *
     * @param  TBuilder  $query
     * @param  list<string|Closure(TBuilder, string): void>  $columns
     */
    public static function search(BuilderContract $query, ?string $term, array $columns): void
    {
        $term = trim((string) $term);

        if ($term === '') {
            return;
        }

        $like = '%'.mb_strtolower(addcslashes($term, '%_\\')).'%';

        $query->where(function ($where) use ($columns, $like) {
            foreach ($columns as $column) {
                if ($column instanceof Closure) {
                    $where->orWhere(fn ($nested) => $column($nested, $like));
                } else {
                    $where->orWhereRaw("lower({$column}) like ? escape ?", [$like, '\\']);
                }
            }
        });
    }

    /**
     * Order the query by the requested column, falling back to the default.
     * A sortable column maps to a database column or to a closure that
     * receives the query and direction (for joins and subqueries).
     *
     * @template TBuilder of BuilderContract
     *
     * @param  TBuilder  $query
     * @param  array<string, mixed>  $validated
     * @param  array<string, string|Closure(TBuilder, string): void>  $sortable
     * @param  array{0: string, 1: 'asc'|'desc'}  $default
     * @return array{sort: string, dir: 'asc'|'desc'}
     */
    public static function sort(BuilderContract $query, array $validated, array $sortable, array $default): array
    {
        $column = $validated['sort'] ?? $default[0];
        $direction = $validated['dir'] ?? ($column === $default[0] ? $default[1] : 'asc');

        $order = $sortable[$column];

        if ($order instanceof Closure) {
            $order($query, $direction);
        } else {
            $query->orderBy($order, $direction);
        }

        // Stable paging when many rows share a value.
        $query->orderBy($query->getModel()->getQualifiedKeyName(), $direction);

        return ['sort' => $column, 'dir' => $direction];
    }

    /**
     * One page of the query, each row through `$present`, in the shape the
     * web table reads. `$extra` rides along, e.g. a view's counts.
     *
     * @param  Closure(mixed): array<string, mixed>  $present
     * @param  array<string, mixed>  $extra
     */
    public static function page(BuilderContract $query, Closure $present, array $extra = []): JsonResponse
    {
        $page = $query->paginate(self::PER_PAGE);

        return response()->json([
            'data' => collect($page->items())->map($present)->values(),
            'currentPage' => $page->currentPage(),
            'lastPage' => $page->lastPage(),
            'total' => $page->total(),
            'from' => $page->firstItem(),
            'to' => $page->lastItem(),
            ...$extra,
        ]);
    }
}
