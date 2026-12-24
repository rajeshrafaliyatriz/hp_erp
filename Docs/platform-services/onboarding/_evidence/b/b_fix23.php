<?php
$f = __DIR__ . '/../../../../../app/Services/Onboarding/NextStepsService.php';
$s = file_get_contents($f);
$start = strpos($s, "    /**\n     * The engine's steps that are still `todo` for this person");
$end = strpos($s, "    /**\n     * The sentence under a step's title");
if ($start === false || $end === false) { echo "markers not found\n"; exit(1); }
$new = <<<'NEWCODE'
    /**
     * The engine's steps that are still `todo` for this person and that stand for an old key that has not been dismissed: engine step key => the step as the engine presents it.
     *
     * ONE question to the engine for all of them (`OnboardingService::statusesFor`), whichever journeys they sit in: one visibility context for the whole dashboard load instead of
     * one per journey, and proofs read only for the steps asked for (plus what they wait on). Only a step whose audience includes this role is asked for; the engine's gate still
     * decides what the person sees, and a step it does not show is simply not in the answer.
     *
     * @param  \Illuminate\Support\Collection<string, int>  $dismissed
     * @return array<string, array<string, mixed>>
     */
    private function todoFromEngine(Viewer $viewer, string $roleKey, $dismissed): array
    {
        $catalogue = CatalogueRegistry::current();
        $keys = [];

        foreach (self::STEPS as $old) {
            if ($old['step'] === null || $dismissed->has($old['key'])) {
                continue;
            }

            $step = $catalogue->step($old['step']);

            if ($step !== null && $step->isForRole($roleKey)) {
                $keys[$step->key] = true;
            }
        }

        if ($keys === []) {
            return [];
        }

        $todo = [];

        foreach ($this->engine()->statusesFor($viewer, array_keys($keys)) as $key => $step) {
            if ($step['status'] === 'todo') {
                $todo[$key] = $step;
            }
        }

        return $todo;
    }


NEWCODE;
$s = substr($s, 0, $start) . $new . substr($s, $end);
$s = str_replace("use App\Domain\Onboarding\Errors\OnboardingNotFound;\n", '', $s);
file_put_contents($f, $s);
echo "ok\n";
