<?php
namespace Z77\Module\Dms\Ui;

use Z77\Shared\Listing\Column;
use Z77\Shared\Listing\ListDefinition;
use Z77\Shared\Listing\ListState;
use Z77\Shared\Listing\Parsers;

/**
 * The Drive's «Papierkorb» as a standard list in its window (listing.md; backend-screen.md §4 «The
 * table rule»; owner 2026-12-20): ⋮ (restore / delete for good) · Name · Ordner · Gelöscht am ·
 * Grösse. Newest deletion first, 50 per page. A list inside a window has no «Spalten» (table
 * rule 7, a named exception). Who deleted a document is not stored, so it is no column.
 *
 * Documents and folders live in a FILE store (`FileRepository`), so the search, the sort and the
 * page cut run here over the rows the domain handed out ({@see \Z77\Module\Dms\Services\DocumentService::listDeleted()}
 * — only what the principal may manage), not in SQL; the contract is a database list's: strictly
 * parsed values, the sort from a fixed `match`, never from input. Only the page is rendered.
 */
final class TrashListing
{
    public const ID = 'dms-trash-find';

    public const LIMIT = 50;

    /** The folder cell of a document whose folder is gone or may not be read. */
    public const NO_FOLDER = '—';

    public static function definition(): ListDefinition
    {
        return new ListDefinition(self::ID, [
            Column::slot('Aktionen'),
            Column::search('f_name', 'Name', 'minmax(12rem, 1.4fr)', 'name', Parsers::text(), fixed: true),
            Column::search('f_folder', 'Ordner', 'minmax(8rem, 1fr)', 'folder', Parsers::text(), priority: '2'),
            Column::search('f_deleted', 'Gelöscht am', '7.5rem', 'deleted', Parsers::dateRange(), descendingFirst: true),
            Column::plain('Grösse', '5.5rem', 'size', numeric: true, priority: '3', descendingFirst: true),
        ], 'deleted', self::LIMIT);
    }

    /**
     * The rows the state asks for: the column searches (case-insensitive, a part of the text as the
     * row shows it; the date as a day, a month or a year), then the sort, ties by id.
     *
     * @param list<array{id: int, name: string, folder: string, deletedAt: ?\DateTimeImmutable, bytes: int}> $rows
     * @return list<array{id: int, name: string, folder: string, deletedAt: ?\DateTimeImmutable, bytes: int}>
     */
    public static function apply(array $rows, ListState $state): array
    {
        $needle = static fn(string $key): string => is_string($state->parsed($key)) ? mb_strtolower(trim($state->parsed($key))) : '';
        $name   = $needle('f_name');
        $folder = $needle('f_folder');
        $range  = $state->parsed('f_deleted');

        $rows = array_values(array_filter($rows, static function (array $row) use ($name, $folder, $range): bool {
            if (is_array($range)) {
                $day = $row['deletedAt']?->format('Y-m-d') ?? '';
                if ($day < $range[0] || $day > $range[1]) {
                    return false;
                }
            }

            return ($name === '' || str_contains(mb_strtolower($row['name']), $name))
                && ($folder === '' || str_contains(mb_strtolower($row['folder']), $folder));
        }));

        $by = match ($state->sort) {
            'name'   => static fn(array $row): string => mb_strtolower($row['name']),
            'folder' => static fn(array $row): string => mb_strtolower($row['folder']),
            'size'   => static fn(array $row): int => $row['bytes'],
            default  => static fn(array $row): int => $row['deletedAt']?->getTimestamp() ?? 0,
        };
        usort($rows, static function (array $a, array $b) use ($by, $state): int {
            $order = $by($a) <=> $by($b) ?: $a['id'] <=> $b['id'];

            return $state->descending ? -$order : $order;
        });

        return $rows;
    }
}
