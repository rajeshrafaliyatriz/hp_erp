# Source this before ANY php/artisan/server command of the Talent E2E. Every DB connection -> the LOCAL clone, so no remote host can be written.
export DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3307 DB_DATABASE=hp_erp_e2e DB_USERNAME=root DB_PASSWORD= DB_URL=
export DB2_HOST=127.0.0.1 DB2_PORT=3307 DB2_DATABASE=hp_erp_e2e DB2_USERNAME=root DB2_PASSWORD= DB2_URL=
export DB3_HOST=127.0.0.1 DB3_PORT=3307 DB3_DATABASE=hp_erp_e2e DB3_USERNAME=root DB3_PASSWORD= DB3_URL=
export MAIL_MAILER=log QUEUE_CONNECTION=sync COMM_FLOOR=enforce
# Uploads (resumes, offer PDFs) go to a LOCAL folder, never to the company bucket.
export DO_SPACES_DRIVER=local DO_SPACES_LOCAL_ROOT=D:/dev/talent-e2e-db/spaces DO_PATH=http://127.0.0.1:8000/e2e-spaces
