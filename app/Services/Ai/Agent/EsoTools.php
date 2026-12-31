<?php

namespace App\Services\Ai\Agent;

use App\Domain\AI\Agent\Tool;
use App\Services\Competency\EsoRunService;

/**
 * "Run ESO X" for every engine agent. The agent does not need to know which data or model a procedure uses.
 * Running one writes nothing in the application, so it needs no permission step.
 */
final class EsoTools
{
    /** @return list<Tool> */
    public static function tools(object $scope): array
    {
        $inst = $scope->selectedInstituteId;

        return [
            new Tool('eso.list', 'The published job procedures (ESO) of this organisation. When a requirement is one of these jobs, run it with eso.run instead of working out your own way.', [], false,
                static fn (): array => ['procedures' => app(EsoRunService::class)->published($inst)]),
            new Tool('eso.run', 'Do a job exactly as its published procedure says, and get the checked result.', ['eso_id' => 'number from eso.list', 'information' => 'the facts the procedure needs'], false,
                static function (array $a) use ($inst, $scope): array {
                    $service = app(EsoRunService::class);
                    $eso = $service->get($inst, (int) ($a['eso_id'] ?? 0));
                    if ($eso === null) {
                        return ['error' => 'No such procedure. Use eso.list.'];
                    }
                    try {
                        return $service->run($eso, ['id' => 0, 'title' => $eso['title']], [], (string) ($a['information'] ?? ''), $inst, $scope->userId);
                    } catch (\InvalidArgumentException $e) {
                        return ['error' => $e->getMessage()];
                    }
                }),
        ];
    }
}
