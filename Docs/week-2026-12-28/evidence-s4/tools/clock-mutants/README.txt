How the clock mutants were run (helper H1, 30 Dec 2026). mutants.json is the list (id, group, label, file, from, to). mutant_bootstrap.php defines ONE broken copy of ONE class in memory
before Composer's autoloader loads the real one. run_mutants.sh runs them through the shared PHPUnit lock (D:/g2g-wpa1-work/phpunit-lock.sh) and prints CAUGHT or SURVIVED per mutant.
The script and the bootstrap keep the paths of the session's scratch folder (the variable S= in run_mutants.sh); point S at this folder to run them again:
  bash run_mutants.sh "b120-minus x-anyok-gone" tests/Unit/Automation/ClockHealthTest.php
