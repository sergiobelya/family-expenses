<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

final readonly class ExpenseReportResultPaginator
{
    private const int MAX_PAGE_BYTES = 3200;

    /**
     * @param list<string> $rows
     * @return non-empty-list<list<string>>
     */
    public function paginate(string $introduction, string $heading, array $rows): array
    {
        $pages = [];
        $pageRows = [];
        $pageBytes = strlen($introduction) + strlen($heading) + 2;

        foreach ($rows as $row) {
            $rowBytes = strlen($row) + 1;
            if ($pageRows !== [] && $pageBytes + $rowBytes > self::MAX_PAGE_BYTES) {
                $pages[] = $pageRows;
                $pageRows = [];
                $pageBytes = strlen($introduction) + strlen($heading) + 2;
            }
            $pageRows[] = $row;
            $pageBytes += $rowBytes;
        }

        if ($pageRows !== [] || $pages === []) {
            $pages[] = $pageRows;
        }

        return $pages;
    }
}
