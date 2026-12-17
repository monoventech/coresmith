--
-- PostgreSQL database dump
--

\restrict k3yFr0mTheOtherPgDump

-- Dumped from database version 17.12 (Debian 17.12-0+deb13u1)
-- Dumped by pg_dump version 17.12 (Debian 17.12-0+deb13u1)

SET statement_timeout = 0;
SET lock_timeout = 0;
SET idle_in_transaction_session_timeout = 0;
SET transaction_timeout = 0;
SET client_encoding = 'UTF8';
SET standard_conforming_strings = on;
SELECT pg_catalog.set_config('search_path', '', false);
SET check_function_bodies = false;
SET xmloption = content;
SET client_min_messages = warning;
SET row_security = off;

CREATE SCHEMA auth;

ALTER SCHEMA auth OWNER TO postgres;

CREATE SCHEMA extensions;

ALTER SCHEMA extensions OWNER TO postgres;

CREATE SCHEMA graphql;

ALTER SCHEMA graphql OWNER TO postgres;

CREATE SCHEMA vault;

ALTER SCHEMA vault OWNER TO postgres;

CREATE EXTENSION IF NOT EXISTS pg_stat_statements WITH SCHEMA extensions;

COMMENT ON EXTENSION pg_stat_statements IS 'track planning and execution statistics of all SQL statements executed';

CREATE EXTENSION IF NOT EXISTS "uuid-ossp" WITH SCHEMA extensions;

COMMENT ON EXTENSION "uuid-ossp" IS 'generate universally unique identifiers (UUIDs)';

CREATE EXTENSION IF NOT EXISTS vector WITH SCHEMA extensions;

CREATE EXTENSION IF NOT EXISTS supabase_vault WITH SCHEMA vault;

CREATE EXTENSION IF NOT EXISTS pg_graphql WITH SCHEMA graphql;

CREATE EXTENSION IF NOT EXISTS pg_cron WITH SCHEMA pg_catalog;

COMMENT ON EXTENSION vector IS 'vector data type and ivfflat and hnsw access methods';

CREATE TYPE public.plan AS ENUM (
    'free',
    'pro'
);

ALTER TYPE public.plan OWNER TO postgres;

CREATE FUNCTION auth.uid() RETURNS uuid
    LANGUAGE sql STABLE
    AS $$ select nullif(current_setting('request.jwt.claim.sub', true), '')::uuid $$;

ALTER FUNCTION auth.uid() OWNER TO postgres;

CREATE FUNCTION extensions.tell_the_api() RETURNS event_trigger
    LANGUAGE plpgsql
    AS $$
BEGIN
  NOTIFY pgrst, 'reload schema';
END;
$$;

ALTER FUNCTION extensions.tell_the_api() OWNER TO postgres;

CREATE FUNCTION public.welcome() RETURNS trigger
    LANGUAGE plpgsql SECURITY DEFINER
    SET search_path TO ''
    AS $$
begin
  insert into public.profiles (id, email) values (new.id, new.email);
  return new;
end;
$$;

ALTER FUNCTION public.welcome() OWNER TO postgres;

SET default_tablespace = '';

SET default_table_access_method = heap;

CREATE TABLE auth.users (
    id uuid NOT NULL,
    email text
);

ALTER TABLE auth.users OWNER TO postgres;

CREATE TABLE public."Odd (name)" (
    id integer NOT NULL,
    v text
);

ALTER TABLE public."Odd (name)" OWNER TO postgres;

CREATE SEQUENCE public."Odd (name)_id_seq"
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public."Odd (name)_id_seq" OWNER TO postgres;

ALTER SEQUENCE public."Odd (name)_id_seq" OWNED BY public."Odd (name)".id;

CREATE TABLE public.documents (
    id uuid DEFAULT extensions.uuid_generate_v4() NOT NULL,
    n bigint NOT NULL,
    owner uuid,
    body text,
    embedding extensions.vector(3)
);

ALTER TABLE public.documents OWNER TO postgres;

ALTER TABLE public.documents ALTER COLUMN n ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public.documents_n_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);

CREATE TABLE public.profiles (
    id uuid NOT NULL,
    email text,
    plan public.plan DEFAULT 'free'::public.plan NOT NULL
);

ALTER TABLE public.profiles OWNER TO postgres;

ALTER TABLE ONLY public."Odd (name)" ALTER COLUMN id SET DEFAULT nextval('public."Odd (name)_id_seq"'::regclass);

--
-- Data for Name: users; Type: TABLE DATA; Schema: auth; Owner: postgres
--

COPY auth.users (id, email) FROM stdin;
11111111-1111-1111-1111-111111111111	ada@example.com
22222222-2222-2222-2222-222222222222	grace@example.com
\.

--
-- Data for Name: Odd (name); Type: TABLE DATA; Schema: public; Owner: postgres
--

COPY public."Odd (name)" (id, v) FROM stdin;
1	CREATE EVENT TRIGGER in a row
2	COPY cron.job (id) FROM stdin;
\.

--
-- Data for Name: documents; Type: TABLE DATA; Schema: public; Owner: postgres
--

COPY public.documents (id, n, owner, body, embedding) FROM stdin;
5281c0df-7ce3-4212-8fa8-f9ab5600893d	1	11111111-1111-1111-1111-111111111111	analytical engines	[1,0,0]
92f5c62d-7e98-4d83-a5ee-4c5ca1527f47	2	22222222-2222-2222-2222-222222222222	compilers	[0,1,0]
\.

--
-- Data for Name: profiles; Type: TABLE DATA; Schema: public; Owner: postgres
--

COPY cron.job (jobid, schedule, command) FROM stdin;
1	0 3 * * *	select 1
\.

COPY vault.secrets (id, name, secret) FROM stdin;
\.

COPY public.profiles (id, email, plan) FROM stdin;
11111111-1111-1111-1111-111111111111	ada@example.com	free
22222222-2222-2222-2222-222222222222	grace@example.com	free
\.

SELECT pg_catalog.setval('public."Odd (name)_id_seq"', 2, true);

SELECT pg_catalog.setval('public.documents_n_seq', 2, true);

ALTER TABLE ONLY auth.users
    ADD CONSTRAINT users_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public."Odd (name)"
    ADD CONSTRAINT "Odd (name)_pkey" PRIMARY KEY (id);

ALTER TABLE ONLY public.documents
    ADD CONSTRAINT documents_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.profiles
    ADD CONSTRAINT profiles_pkey PRIMARY KEY (id);

CREATE INDEX documents_embedding ON public.documents USING hnsw (embedding extensions.vector_cosine_ops);

CREATE TRIGGER on_signup AFTER INSERT ON auth.users FOR EACH ROW EXECUTE FUNCTION public.welcome();

ALTER TABLE ONLY public.documents
    ADD CONSTRAINT documents_owner_fkey FOREIGN KEY (owner) REFERENCES public.profiles(id);

ALTER TABLE ONLY public.profiles
    ADD CONSTRAINT profiles_id_fkey FOREIGN KEY (id) REFERENCES auth.users(id) ON DELETE CASCADE;

CREATE POLICY "Anyone reads" ON public.documents FOR SELECT TO anon, authenticated USING (true);

CREATE POLICY "Give access TO own" ON public.profiles FOR SELECT TO authenticated USING ((auth.uid() = id));

ALTER TABLE public.documents ENABLE ROW LEVEL SECURITY;

CREATE POLICY everyone ON public.documents FOR DELETE USING (false);

ALTER TABLE public.profiles ENABLE ROW LEVEL SECURITY;

CREATE POLICY writes ON public.documents AS RESTRICTIVE FOR INSERT TO service_role WITH CHECK (((body <> 'x'::text) AND (EXISTS ( SELECT 1
   FROM public.profiles p
  WHERE (p.id = documents.owner)))));

GRANT SELECT ON TABLE public."Odd (name)" TO anon;

GRANT SELECT ON TABLE public.documents TO anon;

GRANT SELECT ON TABLE public.profiles TO anon;

CREATE EVENT TRIGGER tell_the_api ON ddl_command_end
         WHEN TAG IN ('CREATE TABLE', 'ALTER TABLE')
   EXECUTE FUNCTION extensions.tell_the_api();

ALTER EVENT TRIGGER tell_the_api OWNER TO postgres;

COMMENT ON EVENT TRIGGER tell_the_api IS 'reloads the API';

--
SELECT pg_catalog.setval('cron.jobid_seq', 1, true);

--
-- PostgreSQL database dump complete
--

\unrestrict k3yFr0mTheOtherPgDump

