# R08.05 Migration management

Applied migrations are recorded by filename and SHA-256. Missing or modified applied migrations block updates. Only restart-safe simple DDL without embedded semicolons is supported at this stage. MariaDB DDL implicitly commits; a failed migration may leave partial schema changes and requires inspection before retry. Backup/restore, fault injection, ordering enforcement for newly introduced older migrations, and production update orchestration remain outstanding. Never edit a released migration; add a new one.
