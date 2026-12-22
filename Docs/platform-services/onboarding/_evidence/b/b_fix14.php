<?php
$root = __DIR__ . '/../../../../../';
function sub($file, $pairs) { global $root; $s = file_get_contents($root . $file); foreach ($pairs as [$a, $b]) { $n = substr_count($s, $a); if ($n !== 1) { echo "COUNT $n in $file: " . substr($a, 0, 70) . "\n"; continue; } $s = str_replace($a, $b, $s); } file_put_contents($root . $file, $s); }
sub('app/Domain/Onboarding/Proof/Proof.php', [
["     * provisioning created it, with its columns still empty).
     *
     * @param  list<string>  \$columns
     */
    public static function fields(string \$table, array \$columns, string \$tenantColumn = 'sub_institute_id', ?string \$softDelete = 'deleted_at'): self
    {
        return new FieldsProof(\$table, \$columns, \$tenantColumn, \$softDelete);
    }",
"     * provisioning created it, with its columns still empty). It says what is missing in words (\"Still blank: address, industry\", \"Not started yet\", \"Filled in\") and reports
     * no `have` / `need`. A column is named by its own name as plain words (`registered_address` -> \"registered address\", a trailing `_id` dropped); `\$labels` (column => words,
     * optional, last) gives a column other words.
     *
     * @param  list<string>  \$columns
     * @param  array<string, string>|null  \$labels
     */
    public static function fields(string \$table, array \$columns, string \$tenantColumn = 'sub_institute_id', ?string \$softDelete = 'deleted_at', ?array \$labels = null): self
    {
        return new FieldsProof(\$table, \$columns, \$tenantColumn, \$softDelete, \$labels);
    }"]]);
// mutation spec M02: the line it searched for moved into base()
sub('Docs/platform-services/onboarding/_evidence/b/mutation/specs.php', [
["'search' => '\$query = DB::table(\$this->table)->where(\$this->tenantColumn, \$context->tenant);', 'replace' => '\$query = DB::table(\$this->table);', 'tests' => [\$P]],",
 "'search' => '\$query = DB::table(\$this->table)->where(\$this->tenantColumn, \$tenant);', 'replace' => '\$query = DB::table(\$this->table);', 'tests' => [\$P]],"]]);
