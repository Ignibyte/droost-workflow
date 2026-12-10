<?php

declare(strict_types=1);

namespace Droost\Workflow\Vcs;

/**
 * Version control that can say when a file was changed, commit by commit.
 *
 * The run-coverage audit asks whether a run was open when a change was
 * made, and a change's time is its commit's.
 */
interface FileHistoryInterface {

  /**
   * The commits that changed one file, newest first.
   *
   * @param string $projectRoot
   *   The repository.
   * @param string $path
   *   The file, relative to the project.
   * @param string $revisions
   *   What to read: a commit (its history) or a range (`a..b`).
   * @param int $limit
   *   The most commits to return; 0 is all of them.
   *
   * @return list<array{commit: string, at: string}>|null
   *   Each commit and the time it was authored (ISO-8601, which a rebase
   *   keeps), or NULL when the repository cannot say.
   */
  public function fileCommits(string $projectRoot, string $path, string $revisions, int $limit = 0): ?array;

}
