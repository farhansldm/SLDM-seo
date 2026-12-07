-- Safely remove duplicate ClientAssignment rows before adding unique index
DELETE FROM "ClientAssignment" a
USING "ClientAssignment" b
WHERE a."clientId" = b."clientId"
  AND a."userId" = b."userId"
  AND (a."assignedAt" > b."assignedAt" OR (a."assignedAt" = b."assignedAt" AND a."id" > b."id"));

-- Safely normalize and deduplicate Website domains per client before adding unique index
UPDATE "Website"
SET "domain" = LOWER(REGEXP_REPLACE(REGEXP_REPLACE(TRIM("domain"), '^https?://', '', 'i'), '/.*$', ''));

DELETE FROM "Website" a
USING "Website" b
WHERE a."clientId" = b."clientId"
  AND a."domain" = b."domain"
  AND (a."createdAt" > b."createdAt" OR (a."createdAt" = b."createdAt" AND a."id" > b."id"));

-- AlterTable
ALTER TABLE "CrawlRun"
ADD COLUMN IF NOT EXISTS "errorMessage" TEXT,
ADD COLUMN IF NOT EXISTS "diagnostics" JSONB;

-- AlterTable
ALTER TABLE "CrawledUrl"
ADD COLUMN IF NOT EXISTS "signals" JSONB;

-- CreateIndex
CREATE UNIQUE INDEX IF NOT EXISTS "ClientAssignment_clientId_userId_key" ON "ClientAssignment"("clientId", "userId");

-- CreateIndex
CREATE UNIQUE INDEX IF NOT EXISTS "Website_clientId_domain_key" ON "Website"("clientId", "domain");
