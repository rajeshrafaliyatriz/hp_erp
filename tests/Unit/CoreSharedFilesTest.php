<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * DRIFT GUARD. These five files are the shared engine's core and exist, byte for byte, in BOTH LMS K-12
 * (next_lms_erp) and G2G (hp_erp) until they move into one package. A change made in only one repo would silently
 * make the two products behave differently, so this test pins their content.
 *
 * To change one on purpose: change it in BOTH repos, then update the hashes below in BOTH copies of this test.
 * No database, no framework boot: it only reads the files.
 */
class CoreSharedFilesTest extends TestCase
{
    private const HASHES = [
        'Contracts/AgentRunner.php' => '91eeb9f6122b6028eaf383b2bc8d89d5',
        'Contracts/ContentSource.php' => '51c93e2ed28714a2bc13a54487be1d6f',
        'Contracts/ContentWriter.php' => 'ab3cfba20cf723948e2bd79a04032db1',
        'Contracts/ProductPack.php' => 'd0e64d5a729a9299ac606c620e312e1b',
        'ProductContext.php' => '8d18d38e99e59842755a3c686842ed04',
        'ProductPackRegistry.php' => '0aa36225edb4d478bb592ef43b519355',
    ];

    public function test_the_shared_core_files_are_unchanged_since_both_repos_were_in_step(): void
    {
        $base = dirname(__DIR__, 2) . '/app/Domain/AI/Core/';

        foreach (self::HASHES as $file => $hash) {
            $this->assertFileExists($base . $file);
            $this->assertSame(
                $hash,
                md5(str_replace("\r", '', (string) file_get_contents($base . $file))),
                "{$file} changed. Change it in K-12 AND G2G, then update the hashes in both copies of this test."
            );
        }
    }
}
