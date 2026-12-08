use std::collections::HashMap;

use chrono::{DateTime, Utc};
use heptapod_core::RunReference;
use heptapod_db::{BoxFuture, DbError, PersistenceFinalizer};
use serde_json::{Map, Value};
use sqlx::{PgPool, Postgres, QueryBuilder, Row, Transaction};
use uuid::Uuid;

use crate::crawl::policy::LinkClassificationPolicy;
use crate::crawl::types::{
    COMPARISON_LIMIT, CrawlArtifact, CrawlDiscoveryReason, CrawlFinding, MAX_ARTIFACT_BYTES,
    MixedContentFinding, PresentationPart,
};

#[derive(Debug, Clone)]
pub struct SiteBrokenLinksSettings {
    pub enabled: bool,
    pub config: Value,
}

#[derive(Debug, Clone)]
pub struct CrawlBaseline {
    pub run_id: i64,
    pub policy_version: Option<i32>,
    pub finding_ids: Vec<String>,
    pub reclassified_ids: Vec<String>,
    pub failing: HashMap<String, (String, String)>,
    pub urls: Vec<CrawlFinding>,
    pub mixed_content: Vec<MixedContentFinding>,
}

#[derive(Debug, Clone)]
pub struct StageSnapshotInput {
    pub site_id: i64,
    pub check_id: i64,
    pub run_id: i64,
    pub claim_token: Uuid,
    pub artifact: CrawlArtifact,
    pub evaluated_finding_ids: Vec<String>,
    pub reclassified_finding_ids: Option<Vec<String>>,
    pub comparison_key: String,
}

#[derive(Debug, thiserror::Error)]
pub enum StageError {
    #[error("Crawl artifact exceeds the maximum byte limit ({bytes} > {MAX_ARTIFACT_BYTES}).")]
    ArtifactTooLarge { bytes: usize, page_cap: usize },

    #[error("crawl staging invariant violated: {0}")]
    Invariant(String),

    #[error("database error: {0}")]
    Db(#[from] DbError),
}

pub trait CrawlStorage: Send + Sync {
    fn read_broken_links_settings<'a>(
        &'a self,
        site_id: i64,
    ) -> BoxFuture<'a, Result<Option<SiteBrokenLinksSettings>, DbError>>;

    fn read_cached_collection<'a>(
        &'a self,
        site_id: i64,
    ) -> BoxFuture<'a, Result<Option<String>, DbError>>;

    fn upsert_collection<'a>(
        &'a self,
        check_id: i64,
        site_id: i64,
        encoded_artifact: &'a str,
        collected_at: DateTime<Utc>,
    ) -> BoxFuture<'a, Result<(), DbError>>;

    fn baseline_for_evaluation<'a>(
        &'a self,
        check_id: i64,
    ) -> BoxFuture<'a, Result<Option<CrawlBaseline>, DbError>>;

    fn stage_snapshot<'a>(
        &'a self,
        input: &'a StageSnapshotInput,
    ) -> BoxFuture<'a, Result<(), StageError>>;
}

#[derive(Clone)]
pub struct PgCrawlStorage {
    pool: PgPool,
}

impl std::fmt::Debug for PgCrawlStorage {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.debug_struct("PgCrawlStorage").finish()
    }
}

impl PgCrawlStorage {
    pub fn new(pool: PgPool) -> Self {
        Self { pool }
    }

    pub fn pool(&self) -> &PgPool {
        &self.pool
    }
}

impl CrawlStorage for PgCrawlStorage {
    fn read_broken_links_settings<'a>(
        &'a self,
        site_id: i64,
    ) -> BoxFuture<'a, Result<Option<SiteBrokenLinksSettings>, DbError>> {
        Box::pin(async move {
            let row: Option<(bool, Value)> = sqlx::query_as(
                "SELECT enabled, config FROM checks WHERE site_id = $1 AND type = 'broken_links' LIMIT 1",
            )
            .bind(site_id)
            .fetch_optional(&self.pool)
            .await?;
            Ok(row.map(|(enabled, config)| SiteBrokenLinksSettings { enabled, config }))
        })
    }

    fn read_cached_collection<'a>(
        &'a self,
        site_id: i64,
    ) -> BoxFuture<'a, Result<Option<String>, DbError>> {
        Box::pin(async move {
            let row: Option<String> = sqlx::query_scalar(
                "SELECT artifact::text FROM crawl_collections WHERE site_id = $1",
            )
            .bind(site_id)
            .fetch_optional(&self.pool)
            .await?;
            Ok(row)
        })
    }

    fn upsert_collection<'a>(
        &'a self,
        check_id: i64,
        site_id: i64,
        encoded_artifact: &'a str,
        collected_at: DateTime<Utc>,
    ) -> BoxFuture<'a, Result<(), DbError>> {
        Box::pin(async move {
            let mut tx = self.pool.begin().await?;
            // Hold FOR KEY SHARE on checks so site deletion waits until collection cache is persisted.
            let exists: Option<i64> =
                sqlx::query_scalar("SELECT id FROM checks WHERE id = $1 FOR KEY SHARE")
                    .bind(check_id)
                    .fetch_optional(&mut *tx)
                    .await?;
            if exists.is_some() {
                sqlx::query(
                    r#"
                    INSERT INTO crawl_collections (site_id, artifact, collected_at)
                    VALUES ($1, $2::jsonb, $3)
                    ON CONFLICT (site_id) DO UPDATE
                    SET artifact = EXCLUDED.artifact,
                        collected_at = EXCLUDED.collected_at
                    "#,
                )
                .bind(site_id)
                .bind(encoded_artifact)
                .bind(collected_at)
                .execute(&mut *tx)
                .await?;
            }
            tx.commit().await?;
            Ok(())
        })
    }

    fn baseline_for_evaluation<'a>(
        &'a self,
        check_id: i64,
    ) -> BoxFuture<'a, Result<Option<CrawlBaseline>, DbError>> {
        Box::pin(async move { load_baseline(&self.pool, check_id).await })
    }

    fn stage_snapshot<'a>(
        &'a self,
        input: &'a StageSnapshotInput,
    ) -> BoxFuture<'a, Result<(), StageError>> {
        Box::pin(async move { stage_snapshot_pg(&self.pool, input).await })
    }
}

async fn load_baseline(pool: &PgPool, check_id: i64) -> Result<Option<CrawlBaseline>, DbError> {
    let row = sqlx::query(
        r#"
        SELECT id, run_id, evaluated_finding_ids, reclassified_finding_ids, classification_policy_version
        FROM crawl_snapshots
        WHERE check_id = $1 AND run_ended_at IS NOT NULL
        ORDER BY run_ended_at DESC, run_id DESC
        LIMIT 1
        "#,
    )
    .bind(check_id)
    .fetch_optional(pool)
    .await?;

    let Some(row) = row else {
        return Ok(None);
    };

    let snapshot_id: i64 = row.try_get("id")?;
    let run_id: i64 = row.try_get("run_id")?;
    let evaluated_val: Value = row.try_get("evaluated_finding_ids")?;
    let reclassified_val: Option<Value> = row.try_get("reclassified_finding_ids")?;
    let policy_version: Option<i16> = row.try_get("classification_policy_version")?;
    let policy_version_i32 = policy_version.map(i32::from);

    let finding_ids: Vec<String> = serde_json::from_value(evaluated_val)
        .map_err(|e| DbError::Invariant(format!("invalid evaluated_finding_ids: {e}")))?;
    let reclassified_ids: Vec<String> = match reclassified_val {
        Some(v) => serde_json::from_value(v)
            .map_err(|e| DbError::Invariant(format!("invalid reclassified_finding_ids: {e}")))?,
        None => Vec::new(),
    };

    // A carried finding was not observed by that crawl: only the streak of its current observation continues.
    let streak_rows = sqlx::query(
        r#"
        SELECT crawled_url, error_message, failing_since, carried_forward, current_error_message, current_failing_since
        FROM crawl_findings
        WHERE snapshot_id = $1
          AND (failing_since IS NOT NULL OR current_failing_since IS NOT NULL)
        "#,
    )
    .bind(snapshot_id)
    .fetch_all(pool)
    .await?;

    let mut failing = HashMap::new();
    for srow in streak_rows {
        let crawled_url: String = srow.try_get("crawled_url")?;
        let carried: Option<bool> = srow.try_get("carried_forward")?;
        let (label, since): (Option<String>, Option<DateTime<Utc>>) = if carried == Some(true) {
            (
                srow.try_get("current_error_message")?,
                srow.try_get("current_failing_since")?,
            )
        } else {
            (
                srow.try_get("error_message")?,
                srow.try_get("failing_since")?,
            )
        };
        if let (Some(lbl), Some(ts)) = (label, since) {
            failing.insert(crawled_url, (lbl, format_iso_utc(ts)));
        }
    }

    let url_rows = sqlx::query(
        r#"
        SELECT crawled_url, relative_crawled_url, status_code, found_on_url, relative_found_on_url,
               link_text, type, error_message, internal, current_error_message, failing_since, failing_days
        FROM crawl_findings
        WHERE snapshot_id = $1
        ORDER BY id ASC
        "#,
    )
    .bind(snapshot_id)
    .fetch_all(pool)
    .await?;

    let mut urls = Vec::with_capacity(url_rows.len());
    for urow in url_rows {
        let status_i16: Option<i16> = urow.try_get("status_code")?;
        let status_u16 = status_i16.and_then(|s| u16::try_from(s).ok());
        let raw_error: Option<String> = urow.try_get("error_message")?;
        let internal: bool = urow.try_get("internal")?;
        let error_message = if policy_version_i32.is_none() {
            LinkClassificationPolicy::legacy_label(status_u16, raw_error.as_deref(), internal)
        } else {
            raw_error
        };
        let failing_since: Option<DateTime<Utc>> = urow.try_get("failing_since")?;
        let failing_days: Option<i16> = urow.try_get("failing_days")?;
        urls.push(CrawlFinding {
            crawled_url: urow.try_get("crawled_url")?,
            relative_crawled_url: urow.try_get("relative_crawled_url")?,
            status_code: status_u16,
            found_on_url: urow.try_get("found_on_url")?,
            relative_found_on_url: urow.try_get("relative_found_on_url")?,
            link_text: urow.try_get("link_text")?,
            resource_type: urow.try_get("type")?,
            error_message,
            internal,
            carried_forward: None,
            current_error_message: urow.try_get("current_error_message")?,
            failing_since: failing_since.map(format_iso_utc),
            failing_days: failing_days.map(i32::from),
            current_failing_since: None,
        });
    }

    let mixed_rows = sqlx::query(
        r#"
        SELECT element_name, mixed_content_url, found_on_url, source_url
        FROM mixed_content_findings
        WHERE snapshot_id = $1
        ORDER BY id ASC
        "#,
    )
    .bind(snapshot_id)
    .fetch_all(pool)
    .await?;

    let mut mixed_content = Vec::with_capacity(mixed_rows.len());
    for mrow in mixed_rows {
        mixed_content.push(MixedContentFinding {
            element_name: mrow.try_get("element_name")?,
            mixed_content_url: mrow.try_get("mixed_content_url")?,
            found_on_url: mrow.try_get("found_on_url")?,
            source_url: mrow.try_get("source_url")?,
            carried_forward: None,
        });
    }

    Ok(Some(CrawlBaseline {
        run_id,
        policy_version: policy_version_i32,
        finding_ids,
        reclassified_ids,
        failing,
        urls,
        mixed_content,
    }))
}

pub fn validate_stage_input(input: &StageSnapshotInput) -> Result<DateTime<Utc>, StageError> {
    let artifact = &input.artifact;
    if !artifact.discovery_complete {
        let has_reason = artifact.notes.iter().any(|note: &PresentationPart| {
            CrawlDiscoveryReason::ALL
                .iter()
                .any(|reason| note.key == format!("crawl.discovery.{}", reason.as_str()))
        });
        if !has_reason {
            return Err(StageError::Invariant(
                "Incomplete crawl discovery requires a declared reason.".to_owned(),
            ));
        }
    }

    if input.evaluated_finding_ids.len() > COMPARISON_LIMIT
        || artifact.observed_urls.len() > COMPARISON_LIMIT
        || artifact.observed_pages.len() > COMPARISON_LIMIT
        || artifact.discovered_urls.len() > COMPARISON_LIMIT
        || artifact.urls.len() > COMPARISON_LIMIT
        || artifact.mixed_content.len() > COMPARISON_LIMIT
    {
        return Err(StageError::Invariant(
            "Staged crawl artifact exceeds COMPARISON_LIMIT.".to_owned(),
        ));
    }

    let collected_at = DateTime::parse_from_rfc3339(&artifact.collected_at)
        .map(|dt| dt.with_timezone(&Utc))
        .map_err(|e| StageError::Invariant(format!("invalid collected_at timestamp: {e}")))?;

    #[derive(serde::Serialize)]
    struct StageSizeRow<'a> {
        #[serde(flatten)]
        artifact: &'a CrawlArtifact,
        evaluated_finding_ids: &'a [String],
        reclassified_finding_ids: Option<&'a [String]>,
        comparison_key: &'a str,
    }
    struct ByteCounter(usize);
    impl std::io::Write for ByteCounter {
        fn write(&mut self, buf: &[u8]) -> std::io::Result<usize> {
            self.0 += buf.len();
            Ok(buf.len())
        }
        fn flush(&mut self) -> std::io::Result<()> {
            Ok(())
        }
    }

    let mut counter = ByteCounter(0);
    serde_json::to_writer(
        &mut counter,
        &StageSizeRow {
            artifact,
            evaluated_finding_ids: &input.evaluated_finding_ids,
            reclassified_finding_ids: input.reclassified_finding_ids.as_deref(),
            comparison_key: &input.comparison_key,
        },
    )
    .map_err(|e| StageError::Invariant(format!("artifact JSON encoding failed: {e}")))?;

    if counter.0 > MAX_ARTIFACT_BYTES {
        let page_cap = artifact
            .settings
            .get("max_pages")
            .and_then(Value::as_u64)
            .unwrap_or(0) as usize;
        return Err(StageError::ArtifactTooLarge {
            bytes: counter.0,
            page_cap,
        });
    }

    Ok(collected_at)
}

async fn stage_snapshot_pg(pool: &PgPool, input: &StageSnapshotInput) -> Result<(), StageError> {
    let collected_at = validate_stage_input(input)?;
    let artifact = &input.artifact;

    let observed_urls_json = serde_json::to_value(&artifact.observed_urls)
        .map_err(|e| StageError::Invariant(e.to_string()))?;
    let observed_pages_json = serde_json::to_value(&artifact.observed_pages)
        .map_err(|e| StageError::Invariant(e.to_string()))?;
    let discovered_urls_json = serde_json::to_value(&artifact.discovered_urls)
        .map_err(|e| StageError::Invariant(e.to_string()))?;
    let settings_json = Value::Object(artifact.settings.clone());
    let evaluated_json = serde_json::to_value(&input.evaluated_finding_ids)
        .map_err(|e| StageError::Invariant(e.to_string()))?;
    let reclassified_json: Option<Value> = match &input.reclassified_finding_ids {
        Some(ids) => {
            Some(serde_json::to_value(ids).map_err(|e| StageError::Invariant(e.to_string()))?)
        }
        None => None,
    };
    let policy_version = artifact
        .classification_policy_version
        .unwrap_or(LinkClassificationPolicy::VERSION) as i16;

    let mut tx = pool.begin().await.map_err(DbError::from)?;
    let existing: Option<Option<DateTime<Utc>>> = sqlx::query_scalar(
        "SELECT run_ended_at FROM crawl_snapshots WHERE run_id = $1 AND claim_token = $2 FOR UPDATE",
    )
    .bind(input.run_id)
    .bind(input.claim_token)
    .fetch_optional(&mut *tx)
    .await
    .map_err(DbError::from)?;

    if let Some(Some(_)) = existing {
        return Err(StageError::Invariant(
            "Cannot stage an accepted crawl artifact.".to_owned(),
        ));
    }

    sqlx::query("DELETE FROM crawl_snapshots WHERE run_id = $1 AND claim_token = $2")
        .bind(input.run_id)
        .bind(input.claim_token)
        .execute(&mut *tx)
        .await
        .map_err(DbError::from)?;

    let snapshot_id: i64 = sqlx::query_scalar(
        r#"
        INSERT INTO crawl_snapshots (
            site_id, check_id, run_id, claim_token,
            truncated, page_cap_reached, time_limit_reached, resource_cap_reached,
            observed_urls, observed_pages, discovered_urls, discovery_complete,
            site_url, target_fingerprint, config_fingerprint, comparison_key,
            collected_at, settings, evaluated_finding_ids, reclassified_finding_ids,
            classification_policy_version
        )
        VALUES (
            $1, $2, $3, $4,
            $5, $6, $7, $8,
            $9, $10, $11, $12,
            $13, $14, $15, $16,
            $17, $18, $19, $20,
            $21
        )
        RETURNING id
        "#,
    )
    .bind(input.site_id)
    .bind(input.check_id)
    .bind(input.run_id)
    .bind(input.claim_token)
    .bind(artifact.truncated)
    .bind(artifact.page_cap_reached)
    .bind(artifact.time_limit_reached)
    .bind(artifact.resource_cap_reached)
    .bind(&observed_urls_json)
    .bind(&observed_pages_json)
    .bind(&discovered_urls_json)
    .bind(artifact.discovery_complete)
    .bind(&artifact.site_url)
    .bind(&artifact.target_fingerprint)
    .bind(artifact.config_fingerprint.as_deref())
    .bind(&input.comparison_key)
    .bind(collected_at)
    .bind(&settings_json)
    .bind(&evaluated_json)
    .bind(&reclassified_json)
    .bind(policy_version)
    .fetch_one(&mut *tx)
    .await
    .map_err(DbError::from)?;

    // Plain OK links (100-399 without a label) are omitted from crawl_findings (#205).
    let non_ok: Vec<&CrawlFinding> = artifact
        .urls
        .iter()
        .filter(|f| f.is_non_ok_finding())
        .collect();

    for chunk in non_ok.chunks(1000) {
        let mut qb: QueryBuilder<'_, Postgres> = QueryBuilder::new(
            "INSERT INTO crawl_findings (\
                snapshot_id, crawled_url, relative_crawled_url, status_code, \
                found_on_url, relative_found_on_url, link_text, type, error_message, \
                internal, carried_forward, current_error_message, failing_since, \
                failing_days, current_failing_since\
            ) ",
        );
        qb.push_values(chunk.iter(), |mut b, finding| {
            let status_i16 = finding.status_code.map(|s| s as i16);
            let failing_since_dt = finding
                .failing_since
                .as_deref()
                .and_then(|s| DateTime::parse_from_rfc3339(s).ok())
                .map(|dt| dt.with_timezone(&Utc));
            let failing_days_i16 = finding
                .failing_days
                .map(|d| d.clamp(0, i32::from(i16::MAX)) as i16);
            let current_failing_since_dt = finding
                .current_failing_since
                .as_deref()
                .and_then(|s| DateTime::parse_from_rfc3339(s).ok())
                .map(|dt| dt.with_timezone(&Utc));

            b.push_bind(snapshot_id)
                .push_bind(&finding.crawled_url)
                .push_bind(&finding.relative_crawled_url)
                .push_bind(status_i16)
                .push_bind(&finding.found_on_url)
                .push_bind(&finding.relative_found_on_url)
                .push_bind(&finding.link_text)
                .push_bind(&finding.resource_type)
                .push_bind(&finding.error_message)
                .push_bind(finding.internal)
                .push_bind(finding.carried_forward)
                .push_bind(&finding.current_error_message)
                .push_bind(failing_since_dt)
                .push_bind(failing_days_i16)
                .push_bind(current_failing_since_dt);
        });
        qb.build().execute(&mut *tx).await.map_err(DbError::from)?;
    }

    for chunk in artifact.mixed_content.chunks(1000) {
        let mut qb: QueryBuilder<'_, Postgres> = QueryBuilder::new(
            "INSERT INTO mixed_content_findings (\
                snapshot_id, element_name, mixed_content_url, found_on_url, \
                source_url, carried_forward\
            ) ",
        );
        qb.push_values(chunk.iter(), |mut b, finding| {
            b.push_bind(snapshot_id)
                .push_bind(&finding.element_name)
                .push_bind(&finding.mixed_content_url)
                .push_bind(&finding.found_on_url)
                .push_bind(&finding.source_url)
                .push_bind(finding.carried_forward);
        });
        qb.build().execute(&mut *tx).await.map_err(DbError::from)?;
    }

    tx.commit().await.map_err(DbError::from)?;
    Ok(())
}

/// Finalizes or discards staged `crawl_snapshots` rows inside `DbResultRecorder`'s transaction.
#[derive(Debug, Default, Clone, Copy)]
pub struct CrawlPersistenceFinalizer;

impl PersistenceFinalizer for CrawlPersistenceFinalizer {
    fn finalize<'a>(
        &'a self,
        tx: &'a mut Transaction<'_, Postgres>,
        run: RunReference,
        claim_token: Uuid,
    ) -> BoxFuture<'a, Result<(), DbError>> {
        Box::pin(async move {
            let row: Option<Option<DateTime<Utc>>> = sqlx::query_scalar(
                "SELECT run_ended_at FROM crawl_snapshots WHERE run_id = $1 AND claim_token = $2 FOR UPDATE",
            )
            .bind(run.id)
            .bind(claim_token)
            .fetch_optional(&mut **tx)
            .await?;

            // Engine errors and no-observation attempts legitimately have no staged artifact.
            let Some(existing_ended_at) = row else {
                return Ok(());
            };
            if let Some(ts) = existing_ended_at
                && ts != run.ended_at
            {
                return Err(DbError::Invariant(
                    "Crawl attempt finalized with a different timestamp.".to_owned(),
                ));
            }
            sqlx::query(
                "UPDATE crawl_snapshots SET run_ended_at = $3 WHERE run_id = $1 AND claim_token = $2",
            )
            .bind(run.id)
            .bind(claim_token)
            .bind(run.ended_at)
            .execute(&mut **tx)
            .await?;
            Ok(())
        })
    }

    fn discard<'a>(
        &'a self,
        tx: &'a mut Transaction<'_, Postgres>,
        run_id: i64,
        claim_token: Uuid,
    ) -> BoxFuture<'a, Result<(), DbError>> {
        Box::pin(async move {
            sqlx::query(
                "DELETE FROM crawl_snapshots WHERE run_id = $1 AND claim_token = $2 AND run_ended_at IS NULL",
            )
            .bind(run_id)
            .bind(claim_token)
            .execute(&mut **tx)
            .await?;
            Ok(())
        })
    }
}

pub fn format_iso_utc(ts: DateTime<Utc>) -> String {
    ts.format("%Y-%m-%dT%H:%M:%S+00:00").to_string()
}

pub fn json_map_from_value(val: &Value) -> Map<String, Value> {
    val.as_object().cloned().unwrap_or_default()
}
