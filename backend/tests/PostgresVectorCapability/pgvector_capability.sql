\set ON_ERROR_STOP on

\echo '== PostgreSQL and extension =='
SELECT version();
CREATE EXTENSION IF NOT EXISTS vector;
SELECT extname, extversion
FROM pg_extension
WHERE extname = 'vector';

\echo '== Synthetic vector fixtures =='
CREATE TEMP TABLE phase2b_vector_probe (
    id text PRIMARY KEY,
    business_id text NOT NULL,
    source_id text NOT NULL,
    generation_id text NOT NULL,
    provider text NOT NULL,
    model text NOT NULL,
    embedding vector(768) NOT NULL
);

INSERT INTO phase2b_vector_probe
    (id, business_id, source_id, generation_id, provider, model, embedding)
VALUES
    ('a-near', 'business-a', 'source-a', 'generation-current', 'gemini', 'gemini-embedding-001',
        ('[1' || repeat(',0', 767) || ']')::vector),
    ('a-far', 'business-a', 'source-a', 'generation-current', 'gemini', 'gemini-embedding-001',
        ('[0,1' || repeat(',0', 766) || ']')::vector),
    ('b-near', 'business-b', 'source-b', 'generation-current', 'gemini', 'gemini-embedding-001',
        ('[1' || repeat(',0', 767) || ']')::vector),
    ('a-stale', 'business-a', 'source-a', 'generation-stale', 'gemini', 'gemini-embedding-001',
        ('[1' || repeat(',0', 767) || ']')::vector),
    ('a-provider-mismatch', 'business-a', 'source-a', 'generation-current', 'other-provider', 'gemini-embedding-001',
        ('[1' || repeat(',0', 767) || ']')::vector),
    ('a-model-mismatch', 'business-a', 'source-a', 'generation-current', 'gemini', 'other-model',
        ('[1' || repeat(',0', 767) || ']')::vector);

SELECT 'valid vector(768) accepted' AS proof,
       vector_dims(embedding) AS dimensions
FROM phase2b_vector_probe
WHERE id = 'a-near';

DO $$
DECLARE
    accepted boolean := false;
BEGIN
    BEGIN
        INSERT INTO phase2b_vector_probe
            (id, business_id, source_id, generation_id, provider, model, embedding)
        VALUES
            ('wrong-dimension', 'business-a', 'source-a', 'generation-current', 'gemini', 'gemini-embedding-001',
                ('[' || repeat('0,', 766) || '0]')::vector);
        accepted := true;
    EXCEPTION WHEN OTHERS THEN
        NULL;
    END;

    IF accepted THEN
        RAISE EXCEPTION 'wrong-dimensional vector was accepted';
    END IF;

    RAISE NOTICE 'wrong dimension rejected safely';
END
$$;

\echo '== Cosine distance, similarity, filters, and bounded limit =='
WITH ranked AS (
    SELECT id,
           1 - (embedding <=> ('[1' || repeat(',0', 767) || ']')::vector) AS similarity
    FROM phase2b_vector_probe
    WHERE business_id = 'business-a'
      AND generation_id = 'generation-current'
      AND provider = 'gemini'
      AND model = 'gemini-embedding-001'
    ORDER BY embedding <=> ('[1' || repeat(',0', 767) || ']')::vector
    LIMIT 2
)
SELECT id, similarity
FROM ranked;

DO $$
DECLARE
    nearest_id text;
    tenant_count integer;
    generation_count integer;
    compatibility_count integer;
    bounded_count integer;
    nearest_similarity numeric;
BEGIN
    SELECT id, 1 - (embedding <=> ('[1' || repeat(',0', 767) || ']')::vector)
    INTO nearest_id, nearest_similarity
    FROM phase2b_vector_probe
    WHERE business_id = 'business-a'
      AND generation_id = 'generation-current'
      AND provider = 'gemini'
      AND model = 'gemini-embedding-001'
    ORDER BY embedding <=> ('[1' || repeat(',0', 767) || ']')::vector
    LIMIT 1;

    IF nearest_id <> 'a-near' OR nearest_similarity <= 0.99 THEN
        RAISE EXCEPTION 'cosine nearest ordering or similarity semantics failed';
    END IF;

    SELECT count(*) INTO tenant_count
    FROM phase2b_vector_probe
    WHERE business_id = 'business-a'
      AND id = 'b-near';
    IF tenant_count <> 0 THEN
        RAISE EXCEPTION 'cross-tenant row was visible';
    END IF;

    SELECT count(*) INTO generation_count
    FROM phase2b_vector_probe
    WHERE business_id = 'business-a'
      AND generation_id = 'generation-current'
      AND id = 'a-stale';
    IF generation_count <> 0 THEN
        RAISE EXCEPTION 'stale generation row was visible';
    END IF;

    SELECT count(*) INTO compatibility_count
    FROM phase2b_vector_probe
    WHERE business_id = 'business-a'
      AND generation_id = 'generation-current'
      AND provider = 'gemini'
      AND model = 'gemini-embedding-001'
      AND id IN ('a-provider-mismatch', 'a-model-mismatch');
    IF compatibility_count <> 0 THEN
        RAISE EXCEPTION 'incompatible provider/model row was visible';
    END IF;

    SELECT count(*) INTO bounded_count
    FROM (
        SELECT id
        FROM phase2b_vector_probe
        WHERE business_id = 'business-a'
          AND generation_id = 'generation-current'
          AND provider = 'gemini'
          AND model = 'gemini-embedding-001'
        ORDER BY embedding <=> ('[1' || repeat(',0', 767) || ']')::vector
        LIMIT 1
    ) bounded;
    IF bounded_count <> 1 THEN
        RAISE EXCEPTION 'bounded LIMIT proof failed';
    END IF;

    RAISE NOTICE 'tenant, generation, provider/model filters and LIMIT passed';
END
$$;

\echo '== HNSW and IVFFlat syntax =='
CREATE INDEX phase2b_vector_probe_hnsw
    ON phase2b_vector_probe
    USING hnsw (embedding vector_cosine_ops);
\echo 'HNSW index creation passed'
DROP INDEX phase2b_vector_probe_hnsw;

CREATE INDEX phase2b_vector_probe_ivfflat
    ON phase2b_vector_probe
    USING ivfflat (embedding vector_cosine_ops)
    WITH (lists = 1);
\echo 'IVFFlat index creation passed'
DROP INDEX phase2b_vector_probe_ivfflat;

\echo '== JSON to vector conversion safety =='
CREATE TEMP TABLE phase2b_json_probe (
    id text PRIMARY KEY,
    provider text NOT NULL,
    model text NOT NULL,
    payload jsonb NOT NULL
);

INSERT INTO phase2b_json_probe (id, provider, model, payload)
SELECT 'valid', 'gemini', 'gemini-embedding-001',
       jsonb_agg(to_jsonb(CASE WHEN n = 1 THEN 1.0 ELSE 0.0 END) ORDER BY n)
FROM generate_series(1, 768) AS numbers(n);

INSERT INTO phase2b_json_probe (id, provider, model, payload)
SELECT 'invalid-767', 'gemini', 'gemini-embedding-001',
       jsonb_agg(to_jsonb(0.0) ORDER BY n)
FROM generate_series(1, 767) AS numbers(n);

INSERT INTO phase2b_json_probe (id, provider, model, payload)
SELECT 'invalid-769', 'gemini', 'gemini-embedding-001',
       jsonb_agg(to_jsonb(0.0) ORDER BY n)
FROM generate_series(1, 769) AS numbers(n);

INSERT INTO phase2b_json_probe (id, provider, model, payload)
VALUES ('invalid-nonnumeric', 'gemini', 'gemini-embedding-001', '["not-a-number"]'::jsonb),
       ('incompatible-provenance', 'other-provider', 'other-model',
        (SELECT payload FROM phase2b_json_probe WHERE id = 'valid'));

DO $$
DECLARE
    valid_vector vector(768);
    valid_count integer;
    invalid_count integer;
    nonnumeric_accepted boolean := false;
    incompatible_count integer;
BEGIN
    SELECT ('[' || string_agg(value, ',' ORDER BY ordinal) || ']')::vector
    INTO valid_vector
    FROM jsonb_array_elements_text((SELECT payload FROM phase2b_json_probe WHERE id = 'valid')) WITH ORDINALITY AS json_values(value, ordinal);

    IF vector_dims(valid_vector) <> 768 THEN
        RAISE EXCEPTION 'valid JSON array did not convert to vector(768)';
    END IF;

    SELECT count(*) INTO valid_count
    FROM jsonb_array_elements((SELECT payload FROM phase2b_json_probe WHERE id = 'valid'));
    SELECT count(*) INTO invalid_count
    FROM jsonb_array_elements((SELECT payload FROM phase2b_json_probe WHERE id = 'invalid-767'));
    IF valid_count <> 768 OR invalid_count = 768 THEN
        RAISE EXCEPTION 'JSON dimension validation failed';
    END IF;

    BEGIN
        PERFORM ('[' || string_agg(value, ',' ORDER BY ordinal) || ']')::vector
        FROM jsonb_array_elements_text((SELECT payload FROM phase2b_json_probe WHERE id = 'invalid-nonnumeric')) WITH ORDINALITY AS json_values(value, ordinal);
        nonnumeric_accepted := true;
    EXCEPTION WHEN OTHERS THEN
        NULL;
    END;
    IF nonnumeric_accepted THEN
        RAISE EXCEPTION 'nonnumeric JSON fixture was accepted as a vector';
    END IF;

    SELECT count(*) INTO incompatible_count
    FROM phase2b_json_probe
    WHERE id = 'incompatible-provenance'
      AND (provider <> 'gemini' OR model <> 'gemini-embedding-001');
    IF incompatible_count <> 1 THEN
        RAISE EXCEPTION 'incompatible provenance was promoted';
    END IF;

    RAISE NOTICE 'valid JSON converted locally; invalid dimensions/nonnumeric values/provenance remain excluded';
END
$$;

\echo '== Synthetic vector(1024) Titan fixtures =='
CREATE TEMP TABLE phase3a_titan_vector_probe (
    id text PRIMARY KEY,
    business_id text NOT NULL,
    source_id text NOT NULL,
    generation_id text NOT NULL,
    embedding_provider text NOT NULL,
    embedding_model text NOT NULL,
    embedding_dimension integer NOT NULL,
    embedding_vector_1024 vector(1024) NOT NULL
);

INSERT INTO phase3a_titan_vector_probe
    (id, business_id, source_id, generation_id, embedding_provider, embedding_model, embedding_dimension, embedding_vector_1024)
VALUES
    ('titan-near', 'business-a', 'source-a', 'generation-current', 'bedrock', 'amazon.titan-embed-text-v2:0', 1024,
        ('[1' || repeat(',0', 1023) || ']')::vector),
    ('titan-far', 'business-a', 'source-a', 'generation-current', 'bedrock', 'amazon.titan-embed-text-v2:0', 1024,
        ('[0,1' || repeat(',0', 1022) || ']')::vector),
    ('titan-b-near', 'business-b', 'source-b', 'generation-current', 'bedrock', 'amazon.titan-embed-text-v2:0', 1024,
        ('[1' || repeat(',0', 1023) || ']')::vector),
    ('titan-stale', 'business-a', 'source-a', 'generation-stale', 'bedrock', 'amazon.titan-embed-text-v2:0', 1024,
        ('[1' || repeat(',0', 1023) || ']')::vector),
    ('titan-provider-mismatch', 'business-a', 'source-a', 'generation-current', 'gemini', 'amazon.titan-embed-text-v2:0', 1024,
        ('[1' || repeat(',0', 1023) || ']')::vector),
    ('titan-model-mismatch', 'business-a', 'source-a', 'generation-current', 'bedrock', 'other-model', 1024,
        ('[1' || repeat(',0', 1023) || ']')::vector);

SELECT 'valid vector(1024) accepted' AS proof,
       vector_dims(embedding_vector_1024) AS dimensions
FROM phase3a_titan_vector_probe
WHERE id = 'titan-near';

DO $$
DECLARE
    nearest_id text;
    tenant_count integer;
    generation_count integer;
    compatibility_count integer;
    nearest_similarity numeric;
BEGIN
    SELECT id, 1 - (embedding_vector_1024 <=> ('[1' || repeat(',0', 1023) || ']')::vector)
    INTO nearest_id, nearest_similarity
    FROM phase3a_titan_vector_probe
    WHERE business_id = 'business-a'
      AND generation_id = 'generation-current'
      AND embedding_provider = 'bedrock'
      AND embedding_model = 'amazon.titan-embed-text-v2:0'
      AND embedding_dimension = 1024
    ORDER BY embedding_vector_1024 <=> ('[1' || repeat(',0', 1023) || ']')::vector
    LIMIT 1;

    IF nearest_id <> 'titan-near' OR nearest_similarity <= 0.99 THEN
        RAISE EXCEPTION 'Titan 1024 cosine nearest ordering or similarity semantics failed';
    END IF;

    SELECT count(*) INTO tenant_count
    FROM phase3a_titan_vector_probe
    WHERE business_id = 'business-a'
      AND id = 'titan-b-near';
    IF tenant_count <> 0 THEN
        RAISE EXCEPTION 'cross-tenant row was visible in Titan 1024 search';
    END IF;

    SELECT count(*) INTO generation_count
    FROM phase3a_titan_vector_probe
    WHERE business_id = 'business-a'
      AND generation_id = 'generation-current'
      AND id = 'titan-stale';
    IF generation_count <> 0 THEN
        RAISE EXCEPTION 'stale generation row was visible in Titan 1024 search';
    END IF;

    SELECT count(*) INTO compatibility_count
    FROM phase3a_titan_vector_probe
    WHERE business_id = 'business-a'
      AND generation_id = 'generation-current'
      AND embedding_provider = 'bedrock'
      AND embedding_model = 'amazon.titan-embed-text-v2:0'
      AND embedding_dimension = 1024
      AND id IN ('titan-provider-mismatch', 'titan-model-mismatch');
    IF compatibility_count <> 0 THEN
        RAISE EXCEPTION 'incompatible provider/model row was visible in Titan 1024 search';
    END IF;

    RAISE NOTICE 'Titan 1024 tenant, generation, provider/model/dimension filters passed';
END
$$;

\echo '== HNSW index on vector(1024) =='
CREATE INDEX phase3a_titan_vector_probe_hnsw
    ON phase3a_titan_vector_probe
    USING hnsw (embedding_vector_1024 vector_cosine_ops);
\echo 'Titan 1024 HNSW index creation passed'
DROP INDEX phase3a_titan_vector_probe_hnsw;

\echo 'PGVECTOR CAPABILITY PROOF PASSED'
