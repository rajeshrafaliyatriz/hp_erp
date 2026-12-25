# The screenshots of the browser runs were removed (25 Dec 2026)

The folder `shots/` held 195 PNG screenshots (21 MB) that the browser runs of 21 to 23 Dec 2026 took as evidence, one per screen and step. They were only evidence of a test, nothing in the app reads them, and the old git on the live app server treated them as text files with CRLF ("CRLF will be replaced by LF"), which showed them as modified and blocked `git pull` there.

They are still in the git history: the last commit that holds them all is `350537f03` (`git show 350537f03:Docs/platform-services/master-setup/_evidence/browser/shots/<file>.png`). The text results of the same runs (the `axe-areas-*.txt` files, `ms_ui_final-20261224.txt` and the scripts beside this note) stay here; running a script again recreates the screenshots in `shots/`, which should not be committed.
