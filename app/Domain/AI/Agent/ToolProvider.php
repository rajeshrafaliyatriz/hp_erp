<?php

namespace App\Domain\AI\Agent;

/** What one product (or a shared capability) offers the agent, already limited to what this caller may do. */
interface ToolProvider
{
    /**
     * @param  object  $scope  the caller's request scope (userId, selectedInstituteId...), the product's own class
     * @return list<Tool>
     */
    public function tools(object $scope): array;
}
