<?php
$root = __DIR__ . '/../../../../../';
function sub($file, $pairs) { global $root; $s = file_get_contents($root . $file); foreach ($pairs as [$a, $b]) { $n = substr_count($s, $a); if ($n !== 1) { echo "COUNT $n in $file: " . substr($a, 0, 80) . "\n"; continue; } $s = str_replace($a, $b, $s); } file_put_contents($root . $file, $s); }

sub('app/Domain/Onboarding/Proof/ProofResult.php', [[
"    /** \"3 departments\" / \"1 department\": the count and its noun, in plain words. */
    public static function counted(int \$have, int \$need, string \$singular, ?string \$plural = null): self
    {
        \$noun = \$have === 1 ? \$singular : (\$plural ?? \$singular . 's');

        return new self(\$have >= \$need, \$have > 0 ? \"{\$have} {\$noun}\" : null, \$have, \$need);
    }",
"    /**
     * \"3 departments\" / \"1 department\": the count and its noun, in plain words.
     *
     * AT ZERO IT SAYS NOTHING: no sentence and no numbers. \"Found 0 of 1\" tells a person nothing (the 1 is a threshold, not something they can count), and the step's own
     * \"Done when ...\" line already says what is needed. Between nothing and enough (0 < have < need) it keeps the sentence and the numbers (\"1 person\", 1 of 2).
     */
    public static function counted(int \$have, int \$need, string \$singular, ?string \$plural = null): self
    {
        if (\$have <= 0) {
            return new self(false);
        }

        \$noun = \$have === 1 ? \$singular : (\$plural ?? \$singular . 's');

        return new self(\$have >= \$need, \"{\$have} {\$noun}\", \$have, \$need);
    }

    /**
     * A count with no noun to name it: the numbers alone (`have` of `need`), and, as for `counted()`, nothing at all at zero.
     */
    public static function numbers(int \$have, int \$need): self
    {
        return \$have <= 0 ? new self(false) : new self(\$have >= \$need, null, \$have, \$need);
    }"]]);

sub('app/Domain/Onboarding/Proof/RowsProof.php', [[
"        if (\$this->noun === null) {
            return new ProofResult(\$have >= \$this->min, null, \$have, \$this->min);
        }

        \$result = ProofResult::counted(\$have, \$this->min, ...Nouns::forms(\$this->noun));

        return \$result;",
"        if (\$this->noun === null) {
            return ProofResult::numbers(\$have, \$this->min);
        }

        return ProofResult::counted(\$have, \$this->min, ...Nouns::forms(\$this->noun));"]]);

sub('app/Domain/Onboarding/Proof/EventProof.php', [
["        if (\$context->tenant <= 0 || (\$this->byViewer && \$context->userId <= 0)) {
            return new ProofResult(false, null, 0, 1);
        }

        \$query = \$this->base(\$context->tenant);

        if (\$this->byViewer) {
            \$query->where('actor_id', \$context->userId);
        }

        \$have = \$query->exists() ? 1 : 0;

        return new ProofResult(\$have === 1, null, \$have, 1);",
"        if (\$context->tenant <= 0 || (\$this->byViewer && \$context->userId <= 0)) {
            return new ProofResult(false);
        }

        \$query = \$this->base(\$context->tenant);

        if (\$this->byViewer) {
            \$query->where('actor_id', \$context->userId);
        }

        return ProofResult::numbers(\$query->exists() ? 1 : 0, 1);"],
["            \$have = isset(\$actors[\$id]) ? 1 : 0;
            \$out[\$id] = new ProofResult(\$have === 1, null, \$have, 1);",
"            \$out[\$id] = ProofResult::numbers(isset(\$actors[\$id]) ? 1 : 0, 1);"]]);

sub('app/Domain/Onboarding/Proof/Custom/StandardRolesProof.php', [[
"        return new ProofResult(\$have >= \$need, \$have > 0 ? \"{\$have} of {\$need} standard roles\" : null, \$have, \$need);",
"        // nothing at zero (see ProofResult::counted); \"3 of 9 standard roles\" with the numbers in between
        return \$have === 0 ? new ProofResult(false) : new ProofResult(\$have >= \$need, \"{\$have} of {\$need} standard roles\", \$have, \$need);"]]);

sub('app/Domain/Onboarding/Proof/Custom/UsableRatingsProof.php', [[
"        return new ProofResult(\$people >= 1, \$people === 0 ? null : (\$people === 1 ? '1 person measured' : \"{\$people} people measured\"), \$people, 1);",
"        // nothing at zero (see ProofResult::counted)
        return \$people === 0 ? new ProofResult(false) : new ProofResult(true, \$people === 1 ? '1 person measured' : \"{\$people} people measured\", \$people, 1);"]]);

sub('app/Domain/Onboarding/Proof/Custom/MyUsableRatingsProof.php', [
["        if (\$context->userId <= 0) {
            return new ProofResult(false, null, 0, 1);
        }",
"        if (\$context->userId <= 0) {
            return new ProofResult(false);
        }"],
["        return new ProofResult(\$have >= 1, \$have === 0 ? null : (\$have === 1 ? '1 rating' : \"{\$have} ratings\"), \$have, 1);",
"        // nothing at zero (see ProofResult::counted)
        return \$have === 0 ? new ProofResult(false) : new ProofResult(true, \$have === 1 ? '1 rating' : \"{\$have} ratings\", \$have, 1);"]]);

sub('app/Domain/Onboarding/Proof/PeopleProof.php', [[
"            return new ProofResult(false, null, 0, \$this->min);",
"            return new ProofResult(false);"]]);
sub('tests/Unit/Onboarding/ProofsTest.php', [[
"        \$this->assertSame(0, Proof::rows('fx_departments')->evaluate(\$this->ctx(self::T))->have);",
"        \$this->assertNull(Proof::rows('fx_departments')->evaluate(\$this->ctx(self::T))->have, 'nothing found says nothing');"]]);
