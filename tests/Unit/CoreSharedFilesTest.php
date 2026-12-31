<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * DRIFT GUARD. These files are the shared engine's core (Core/ and the two Orchestration files) and exist, byte for byte, in BOTH LMS K-12
 * (next_lms_erp) and G2G (hp_erp) until they move into one package. A change made in only one repo would silently
 * make the two products behave differently, so this test pins their content.
 *
 * To change one on purpose: change it in BOTH repos, then update the hashes below in BOTH copies of this test.
 * No database, no framework boot: it only reads the files.
 */
class CoreSharedFilesTest extends TestCase
{
    private const HASHES = [
        'Core/Contracts/AgentRunner.php' => '91eeb9f6122b6028eaf383b2bc8d89d5',
        'Core/Contracts/ContentSource.php' => '51c93e2ed28714a2bc13a54487be1d6f',
        'Core/Contracts/ContentWriter.php' => 'ab3cfba20cf723948e2bd79a04032db1',
        'Core/Contracts/ProductPack.php' => 'd0e64d5a729a9299ac606c620e312e1b',
        'Core/ProductContext.php' => '8d18d38e99e59842755a3c686842ed04',
        'Core/ProductPackRegistry.php' => '0aa36225edb4d478bb592ef43b519355',
        'Orchestration/AgentDescriptor.php' => '59a70b01a927c114497b905ba2bad52f',
        'Orchestration/AgentHandoffBus.php' => 'fec30a452af3337c95577e510783c971',
        'ModuleAutomation/ModuleAnalyzer.php' => '841b3b9c7cee2dca88506bbf9363d658',
        'ModuleAutomation/BlueprintPlanner.php' => 'f8242e9da9234eb957be53dfd4f2ef72',
        'ModuleAutomation/BlueprintValidator.php' => '70002e2a425871c0e3ebef6ca2d6ab4a',
        'ModuleAutomation/AutomationJobs.php' => 'da6ebcc71db0511198518d27a933d744',
        'ModuleAutomation/OperationTools.php' => '0890746b43cb311509bd8cff992c4572',
        'Improvement/ActiveRules.php' => '38d9f15435fd352846dfb7af8e7c1761',
        'Improvement/ImprovementApi.php' => 'c970490b87d4ac98a035f12d3d3a24db',
        'Improvement/ImprovementEngine.php' => '9a7600d3efd40a4bcc7970cdaa0ee053',
        'Improvement/ImprovementStore.php' => 'eaf0f665af0d1ff973c6291b5d76f9c6',
        'Improvement/ImprovementTarget.php' => '12336153cdaa48a4bfe04ebf7a7961cd',
        'Improvement/ModelCaller.php' => '415ce0b13d2d63da2c6b6b61d63e0e97',
        'Improvement/RunLog.php' => '2b0bc6a3c0de9098858f334a6ac2e378',
        'Improvement/SampleCases.php' => 'd809a84f26e706d1727d14ad70514f12',
        'Improvement/Scorer.php' => '4d16225107e19c1f5ecbf0dbb2365bea',
        'Improvement/Standalone.php' => '72230ad4c2dcb1c8f08a116c355ef660',
        'Agent/KnowledgeToolProvider.php' => '4be9321b9ad31c3374aa3ce38b3f8c0c',
        'Agent/Tool.php' => '94acdfc6dbbf11cf261f8b4fc3dd379b',
        'Agent/ToolProvider.php' => '9b15877b9efb6467d79bedb4f377aaf4',
        'Agent/UniversalAgent.php' => 'd9da0bc29a270e6922924e60ed25e0a2',
        'Agent/AppApiTools.php' => '3c4765b4e4984c6c560cee8e990eeaa2',
        'Agent/DataTools.php' => '835692bcbab1cf5837f0eb3bac4dc004',
        'Agent/OrgDataReader.php' => '6c90c61fbb8af8c9ce537b156585b005',
    ];

    public function test_the_shared_core_files_are_unchanged_since_both_repos_were_in_step(): void
    {
        $base = dirname(__DIR__, 2) . '/app/Domain/AI/';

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
