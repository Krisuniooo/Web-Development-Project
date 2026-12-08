--
-- PostgreSQL database dump
--

\restrict q6FfEwQ2WpXgCNPBkgviVxxIqGOfgiexe255Qejowqze9aeOkZd6684OXS0vpLE

-- Dumped from database version 18.7 (Debian 18.7-1.pgdg13+5)
-- Dumped by pg_dump version 18.7 (Debian 18.7-1.pgdg13+5)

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

ALTER TABLE IF EXISTS ONLY public.server_exempt_roles DROP CONSTRAINT IF EXISTS server_exempt_roles_server_id_fkey;
ALTER TABLE IF EXISTS ONLY public.moderation_events DROP CONSTRAINT IF EXISTS moderation_events_channel_id_fkey;
ALTER TABLE IF EXISTS ONLY public.channels DROP CONSTRAINT IF EXISTS channels_server_id_fkey;
ALTER TABLE IF EXISTS ONLY public.channel_rules DROP CONSTRAINT IF EXISTS channel_rules_channel_id_fkey;
ALTER TABLE IF EXISTS ONLY public.channel_checks DROP CONSTRAINT IF EXISTS channel_checks_channel_id_fkey;
ALTER TABLE IF EXISTS ONLY public.bug_reports DROP CONSTRAINT IF EXISTS bug_reports_server_id_fkey;
DROP TRIGGER IF EXISTS servers_set_updated_at ON public.servers;
DROP TRIGGER IF EXISTS channels_set_updated_at ON public.channels;
DROP TRIGGER IF EXISTS channel_rules_set_updated_at ON public.channel_rules;
DROP TRIGGER IF EXISTS bug_reports_set_updated_at ON public.bug_reports;
DROP TRIGGER IF EXISTS bot_accounts_set_updated_at ON public.bot_accounts;
DROP TRIGGER IF EXISTS admin_users_set_updated_at ON public.admin_users;
DROP INDEX IF EXISTS public.moderation_events_wrong_marked_idx;
DROP INDEX IF EXISTS public.moderation_events_unstripped_created_at_idx;
DROP INDEX IF EXISTS public.moderation_events_is_wrong_idx;
DROP INDEX IF EXISTS public.moderation_events_channel_wrong_id_idx;
DROP INDEX IF EXISTS public.moderation_events_channel_platform_id_idx;
DROP INDEX IF EXISTS public.moderation_events_channel_id_id_idx;
DROP INDEX IF EXISTS public.moderation_events_channel_id_created_at_idx;
DROP INDEX IF EXISTS public.moderation_events_channel_category_id_idx;
DROP INDEX IF EXISTS public.moderation_events_channel_author_created_at_idx;
DROP INDEX IF EXISTS public.moderation_events_channel_action_id_idx;
DROP INDEX IF EXISTS public.idx_servers_unverified_report_expires;
DROP INDEX IF EXISTS public.idx_servers_report_verify_token_hash;
DROP INDEX IF EXISTS public.idx_servers_removed_updated_at;
DROP INDEX IF EXISTS public.idx_rate_limits_hit_at;
DROP INDEX IF EXISTS public.idx_rate_limits_bucket_hit_at;
DROP INDEX IF EXISTS public.idx_bug_reports_status_created;
DROP INDEX IF EXISTS public.idx_bug_reports_server_created;
DROP INDEX IF EXISTS public.idx_bug_reports_created_at;
ALTER TABLE IF EXISTS ONLY public.service_status DROP CONSTRAINT IF EXISTS service_status_pkey;
ALTER TABLE IF EXISTS ONLY public.servers DROP CONSTRAINT IF EXISTS servers_platform_platform_server_id_key;
ALTER TABLE IF EXISTS ONLY public.servers DROP CONSTRAINT IF EXISTS servers_pkey;
ALTER TABLE IF EXISTS ONLY public.server_exempt_roles DROP CONSTRAINT IF EXISTS server_exempt_roles_pkey;
ALTER TABLE IF EXISTS ONLY public.schema_migrations DROP CONSTRAINT IF EXISTS schema_migrations_pkey;
ALTER TABLE IF EXISTS ONLY public.moderation_events DROP CONSTRAINT IF EXISTS moderation_events_pkey;
ALTER TABLE IF EXISTS ONLY public.channels DROP CONSTRAINT IF EXISTS channels_server_id_slot_key;
ALTER TABLE IF EXISTS ONLY public.channels DROP CONSTRAINT IF EXISTS channels_server_id_platform_channel_id_key;
ALTER TABLE IF EXISTS ONLY public.channels DROP CONSTRAINT IF EXISTS channels_pkey;
ALTER TABLE IF EXISTS ONLY public.channel_rules DROP CONSTRAINT IF EXISTS channel_rules_pkey;
ALTER TABLE IF EXISTS ONLY public.channel_checks DROP CONSTRAINT IF EXISTS channel_checks_pkey;
ALTER TABLE IF EXISTS ONLY public.bug_reports DROP CONSTRAINT IF EXISTS bug_reports_pkey;
ALTER TABLE IF EXISTS ONLY public.bot_accounts DROP CONSTRAINT IF EXISTS bot_accounts_pkey;
ALTER TABLE IF EXISTS ONLY public.admin_users DROP CONSTRAINT IF EXISTS admin_users_username_key;
ALTER TABLE IF EXISTS ONLY public.admin_users DROP CONSTRAINT IF EXISTS admin_users_pkey;
ALTER TABLE IF EXISTS public.bug_reports ALTER COLUMN id DROP DEFAULT;
DROP VIEW IF EXISTS public.wrong_decision_events;
DROP TABLE IF EXISTS public.service_status;
DROP TABLE IF EXISTS public.server_exempt_roles;
DROP TABLE IF EXISTS public.schema_migrations;
DROP TABLE IF EXISTS public.rate_limits;
DROP TABLE IF EXISTS public.moderation_events;
DROP TABLE IF EXISTS public.channels;
DROP TABLE IF EXISTS public.channel_rules;
DROP TABLE IF EXISTS public.channel_checks;
DROP SEQUENCE IF EXISTS public.bug_reports_id_seq;
DROP VIEW IF EXISTS public.bug_report_overview;
DROP TABLE IF EXISTS public.servers;
DROP TABLE IF EXISTS public.bug_reports;
DROP TABLE IF EXISTS public.bot_accounts;
DROP TABLE IF EXISTS public.admin_users;
DROP FUNCTION IF EXISTS public.set_updated_at();
DROP TYPE IF EXISTS public.server_status;
DROP TYPE IF EXISTS public.moderation_model;
DROP TYPE IF EXISTS public.moderation_level;
DROP TYPE IF EXISTS public.moderation_category;
DROP TYPE IF EXISTS public.moderation_action;
DROP TYPE IF EXISTS public.chat_language;
DROP TYPE IF EXISTS public.channel_status;
DROP TYPE IF EXISTS public.bug_report_status;
--
-- Name: bug_report_status; Type: TYPE; Schema: public; Owner: -
--

CREATE TYPE public.bug_report_status AS ENUM (
    'open',
    'resolved'
);


--
-- Name: channel_status; Type: TYPE; Schema: public; Owner: -
--

CREATE TYPE public.channel_status AS ENUM (
    'active',
    'paused'
);


--
-- Name: chat_language; Type: TYPE; Schema: public; Owner: -
--

CREATE TYPE public.chat_language AS ENUM (
    'en',
    'pl'
);


--
-- Name: moderation_action; Type: TYPE; Schema: public; Owner: -
--

CREATE TYPE public.moderation_action AS ENUM (
    'flag',
    'delete',
    'timeout',
    'ban'
);


--
-- Name: moderation_category; Type: TYPE; Schema: public; Owner: -
--

CREATE TYPE public.moderation_category AS ENUM (
    'racism',
    'harassment',
    'profanity',
    'scam'
);


--
-- Name: moderation_level; Type: TYPE; Schema: public; Owner: -
--

CREATE TYPE public.moderation_level AS ENUM (
    'off',
    'relaxed',
    'balanced',
    'strict'
);


--
-- Name: moderation_model; Type: TYPE; Schema: public; Owner: -
--

CREATE TYPE public.moderation_model AS ENUM (
    'basal-mini',
    'basal-pico'
);


--
-- Name: server_status; Type: TYPE; Schema: public; Owner: -
--

CREATE TYPE public.server_status AS ENUM (
    'active',
    'removed'
);


--
-- Name: set_updated_at(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.set_updated_at() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
BEGIN
    NEW.updated_at = now();
    RETURN NEW;
END;
$$;


SET default_tablespace = '';

SET default_table_access_method = heap;

--
-- Name: admin_users; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.admin_users (
    id bigint NOT NULL,
    username text NOT NULL,
    password_hash text NOT NULL,
    role text DEFAULT 'admin'::text NOT NULL,
    last_login_at timestamp with time zone,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT admin_users_role_check CHECK ((role = 'admin'::text)),
    CONSTRAINT admin_users_username_check CHECK (((char_length(username) >= 3) AND (char_length(username) <= 64))),
    CONSTRAINT admin_users_username_lower CHECK ((username = lower(username)))
);


--
-- Name: admin_users_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

ALTER TABLE public.admin_users ALTER COLUMN id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public.admin_users_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);


--
-- Name: bot_accounts; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.bot_accounts (
    platform text NOT NULL,
    platform_user_id text NOT NULL,
    name text NOT NULL,
    refresh_token text NOT NULL,
    access_token text NOT NULL,
    access_expires_at timestamp with time zone NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL
);


--
-- Name: bug_reports; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.bug_reports (
    id bigint NOT NULL,
    server_id bigint NOT NULL,
    reporter_platform_id text NOT NULL,
    reporter_name text NOT NULL,
    title text NOT NULL,
    description text NOT NULL,
    screenshot_path text,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    status public.bug_report_status DEFAULT 'open'::public.bug_report_status NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT bug_reports_description_check CHECK (((char_length(description) >= 10) AND (char_length(description) <= 2000))),
    CONSTRAINT bug_reports_title_check CHECK (((char_length(title) >= 3) AND (char_length(title) <= 120)))
);


--
-- Name: servers; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.servers (
    id bigint NOT NULL,
    platform text NOT NULL,
    platform_server_id text NOT NULL,
    name text NOT NULL,
    status public.server_status DEFAULT 'active'::public.server_status NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    admins_exempt boolean DEFAULT true NOT NULL,
    bot_is_moderator boolean,
    report_email text,
    report_language public.chat_language DEFAULT 'en'::public.chat_language NOT NULL,
    report_sent_at timestamp with time zone,
    report_email_verified_at timestamp with time zone,
    report_verify_token_hash text,
    report_verify_sent_at timestamp with time zone,
    report_verify_expires_at timestamp with time zone,
    report_manual_sent_at timestamp with time zone,
    CONSTRAINT servers_report_email_non_empty CHECK (((report_email IS NULL) OR (length(TRIM(BOTH FROM report_email)) > 0)))
);


--
-- Name: bug_report_overview; Type: VIEW; Schema: public; Owner: -
--

CREATE VIEW public.bug_report_overview AS
 SELECT b.id,
    b.server_id,
    s.platform,
    s.platform_server_id,
    s.name AS server_name,
    b.reporter_platform_id,
    b.reporter_name,
    b.title,
    b.description,
    b.screenshot_path,
    b.status,
    b.created_at,
    b.updated_at
   FROM (public.bug_reports b
     JOIN public.servers s ON ((s.id = b.server_id)));


--
-- Name: bug_reports_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.bug_reports_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: bug_reports_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.bug_reports_id_seq OWNED BY public.bug_reports.id;


--
-- Name: channel_checks; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.channel_checks (
    channel_id bigint NOT NULL,
    day date NOT NULL,
    checked integer DEFAULT 0 NOT NULL
);


--
-- Name: channel_rules; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.channel_rules (
    channel_id bigint NOT NULL,
    category public.moderation_category NOT NULL,
    level public.moderation_level NOT NULL,
    action public.moderation_action NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL
);


--
-- Name: channels; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.channels (
    id bigint NOT NULL,
    server_id bigint NOT NULL,
    slot smallint NOT NULL,
    platform_channel_id text NOT NULL,
    name text NOT NULL,
    model public.moderation_model NOT NULL,
    language public.chat_language NOT NULL,
    status public.channel_status DEFAULT 'active'::public.channel_status NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    timeout_seconds integer DEFAULT 600 NOT NULL,
    escalation_after smallint DEFAULT 0 NOT NULL,
    escalation_window_minutes integer DEFAULT 60 NOT NULL,
    CONSTRAINT channels_check CHECK (((model <> 'basal-pico'::public.moderation_model) OR (language = 'en'::public.chat_language))),
    CONSTRAINT channels_escalation_after_check CHECK ((escalation_after = ANY (ARRAY[0, 2, 3, 5]))),
    CONSTRAINT channels_escalation_window_minutes_check CHECK (((escalation_window_minutes >= 10) AND (escalation_window_minutes <= 10080))),
    CONSTRAINT channels_slot_check CHECK ((slot = ANY (ARRAY[1, 2]))),
    CONSTRAINT channels_timeout_seconds_check CHECK (((timeout_seconds >= 60) AND (timeout_seconds <= 86400)))
);


--
-- Name: channels_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

ALTER TABLE public.channels ALTER COLUMN id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public.channels_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);


--
-- Name: moderation_events; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.moderation_events (
    id bigint NOT NULL,
    channel_id bigint NOT NULL,
    platform_channel_id text NOT NULL,
    channel_name text NOT NULL,
    platform_message_id text NOT NULL,
    author_platform_id text,
    author_name text,
    category public.moderation_category NOT NULL,
    level public.moderation_level NOT NULL,
    model text NOT NULL,
    action public.moderation_action NOT NULL,
    content text,
    score double precision,
    failure text,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    is_wrong boolean DEFAULT false NOT NULL,
    marked_wrong_at timestamp with time zone,
    language public.chat_language
);


--
-- Name: moderation_events_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

ALTER TABLE public.moderation_events ALTER COLUMN id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public.moderation_events_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);


--
-- Name: rate_limits; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.rate_limits (
    bucket text NOT NULL,
    hit_at timestamp with time zone DEFAULT now() NOT NULL
);


--
-- Name: schema_migrations; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.schema_migrations (
    name text NOT NULL,
    applied_at timestamp with time zone DEFAULT now() NOT NULL
);


--
-- Name: server_exempt_roles; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.server_exempt_roles (
    server_id bigint NOT NULL,
    platform_role_id text NOT NULL
);


--
-- Name: servers_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

ALTER TABLE public.servers ALTER COLUMN id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public.servers_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);


--
-- Name: service_status; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.service_status (
    service text NOT NULL,
    seen_at timestamp with time zone DEFAULT now() NOT NULL
);


--
-- Name: wrong_decision_events; Type: VIEW; Schema: public; Owner: -
--

CREATE VIEW public.wrong_decision_events AS
 SELECT e.id,
    s.platform,
    s.name AS server_name,
    e.channel_name,
    COALESCE(e.language, c.language) AS language,
    e.category,
    e.level,
    e.model,
    e.action,
    e.content,
    e.score,
    e.author_name,
    e.created_at,
    e.marked_wrong_at
   FROM ((public.moderation_events e
     JOIN public.channels c ON ((c.id = e.channel_id)))
     JOIN public.servers s ON ((s.id = c.server_id)))
  WHERE (e.is_wrong = true);


--
-- Name: bug_reports id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.bug_reports ALTER COLUMN id SET DEFAULT nextval('public.bug_reports_id_seq'::regclass);


--
-- Data for Name: admin_users; Type: TABLE DATA; Schema: public; Owner: -
--

COPY public.admin_users (id, username, password_hash, role, last_login_at, created_at, updated_at) FROM stdin;
\.


--
-- Data for Name: bot_accounts; Type: TABLE DATA; Schema: public; Owner: -
--

COPY public.bot_accounts (platform, platform_user_id, name, refresh_token, access_token, access_expires_at, created_at, updated_at) FROM stdin;
\.


--
-- Data for Name: bug_reports; Type: TABLE DATA; Schema: public; Owner: -
--

COPY public.bug_reports (id, server_id, reporter_platform_id, reporter_name, title, description, screenshot_path, created_at, status, updated_at) FROM stdin;
1	1	200000000000000001	DemoMod	Edited phishing link took 4 seconds to delete	A member edited a clean message into a crypto giveaway link on #general. The bot removed it after a brief delay.	\N	2026-12-07 19:15:00+00	open	2026-12-08 23:49:00.591509+00
2	2	900000001	DemoStreamer	Twitch /mod reminder shown after re-modding bot	Reminder cleared automatically after the next 60-second moderator sync cycle.	\N	2026-12-06 11:30:00+00	resolved	2026-12-08 23:49:00.591509+00
\.


--
-- Data for Name: channel_checks; Type: TABLE DATA; Schema: public; Owner: -
--

COPY public.channel_checks (channel_id, day, checked) FROM stdin;
1	2026-12-01	142
1	2026-12-02	189
1	2026-12-03	165
1	2026-12-04	210
1	2026-12-05	248
1	2026-12-06	195
1	2026-12-07	231
2	2026-12-05	74
2	2026-12-06	88
2	2026-12-07	95
\.


--
-- Data for Name: channel_rules; Type: TABLE DATA; Schema: public; Owner: -
--

COPY public.channel_rules (channel_id, category, level, action, updated_at) FROM stdin;
1	racism	balanced	timeout	2026-12-08 23:49:00.591509+00
1	harassment	balanced	delete	2026-12-08 23:49:00.591509+00
1	profanity	relaxed	flag	2026-12-08 23:49:00.591509+00
1	scam	balanced	delete	2026-12-08 23:49:00.591509+00
2	racism	balanced	timeout	2026-12-08 23:49:00.591509+00
2	harassment	balanced	delete	2026-12-08 23:49:00.591509+00
2	profanity	relaxed	flag	2026-12-08 23:49:00.591509+00
2	scam	balanced	delete	2026-12-08 23:49:00.591509+00
3	racism	balanced	timeout	2026-12-08 23:49:00.591509+00
3	harassment	balanced	delete	2026-12-08 23:49:00.591509+00
3	profanity	relaxed	flag	2026-12-08 23:49:00.591509+00
3	scam	balanced	delete	2026-12-08 23:49:00.591509+00
\.


--
-- Data for Name: channels; Type: TABLE DATA; Schema: public; Owner: -
--

COPY public.channels (id, server_id, slot, platform_channel_id, name, model, language, status, created_at, updated_at, timeout_seconds, escalation_after, escalation_window_minutes) FROM stdin;
1	1	1	500000000000000001	general	basal-mini	pl	active	2026-12-08 23:49:00.591509+00	2026-12-08 23:49:00.591509+00	600	3	60
2	1	2	500000000000000002	english-chat	basal-pico	en	active	2026-12-08 23:49:00.591509+00	2026-12-08 23:49:00.591509+00	300	2	1440
3	2	1	900000001	DemoStreamer	basal-mini	en	active	2026-12-08 23:49:00.591509+00	2026-12-08 23:49:00.591509+00	600	0	60
\.


--
-- Data for Name: moderation_events; Type: TABLE DATA; Schema: public; Owner: -
--

COPY public.moderation_events (id, channel_id, platform_channel_id, channel_name, platform_message_id, author_platform_id, author_name, category, level, model, action, content, score, failure, created_at, is_wrong, marked_wrong_at, language) FROM stdin;
1	1	500000000000000001	general	600000000000000001	700000000000000001	DemoChatter1	scam	balanced	basal-mini	delete	Free Nitro giveaway! Claim fast at scam-demo.invalid/gift	0.96	\N	2026-12-06 14:10:00+00	f	\N	pl
2	1	500000000000000001	general	600000000000000002	700000000000000002	DemoChatter2	harassment	balanced	basal-mini	delete	Synthetic sample toxic insult for demo log.	0.91	\N	2026-12-06 18:22:00+00	f	\N	pl
3	1	500000000000000001	general	600000000000000003	700000000000000002	DemoChatter2	harassment	balanced	basal-mini	timeout	Synthetic repeat insult triggering escalation.	0.93	\N	2026-12-06 18:25:00+00	f	\N	pl
4	1	500000000000000001	general	600000000000000004	700000000000000003	DemoGamer	profanity	relaxed	basal-mini	flag	This raid boss destroyed our team again!	0.74	\N	2026-12-07 08:50:00+00	t	2026-12-07 09:05:00+00	pl
5	1	500000000000000001	general	600000000000000005	700000000000000004	DemoSpammer	racism	balanced	basal-mini	timeout	Synthetic sample hate-speech message for demo.	0.95	\N	2026-12-07 15:40:00+00	f	\N	pl
6	1	500000000000000001	general	600000000000000006	700000000000000005	DemoTrader	scam	balanced	basal-mini	flag	Check out the official patch notes link on discord.com!	0.72	\N	2026-12-07 17:00:00+00	t	2026-12-07 17:12:00+00	pl
\.


--
-- Data for Name: rate_limits; Type: TABLE DATA; Schema: public; Owner: -
--

COPY public.rate_limits (bucket, hit_at) FROM stdin;
\.


--
-- Data for Name: schema_migrations; Type: TABLE DATA; Schema: public; Owner: -
--

COPY public.schema_migrations (name, applied_at) FROM stdin;
0001_initial_schema	2026-12-08 23:48:59.27365+00
0002_moderation_exemptions	2026-12-08 23:48:59.370912+00
0003_bot_accounts	2026-12-08 23:48:59.435184+00
0004_bot_moderator	2026-12-08 23:48:59.5353+00
0005_channel_timeout	2026-12-08 23:48:59.602351+00
0006_escalation	2026-12-08 23:48:59.669046+00
0007_event_feedback	2026-12-08 23:48:59.736502+00
0008_log_filter_indexes	2026-12-08 23:48:59.8021+00
0009_weekly_reports	2026-12-08 23:48:59.873975+00
0010_scam_category	2026-12-08 23:48:59.952679+00
0011_bug_reports	2026-12-08 23:49:00.024045+00
0012_admin_panel	2026-12-08 23:49:00.102691+00
0013_admin_hardening	2026-12-08 23:49:00.185889+00
0014_report_verification_and_limits	2026-12-08 23:49:00.257503+00
0015_report_manual_sent_at	2026-12-08 23:49:00.379764+00
0016_rate_limits	2026-12-08 23:49:00.448776+00
0017_cleanup_and_admin_indexes	2026-12-08 23:49:00.524399+00
\.


--
-- Data for Name: server_exempt_roles; Type: TABLE DATA; Schema: public; Owner: -
--

COPY public.server_exempt_roles (server_id, platform_role_id) FROM stdin;
1	400000000000000002
\.


--
-- Data for Name: servers; Type: TABLE DATA; Schema: public; Owner: -
--

COPY public.servers (id, platform, platform_server_id, name, status, created_at, updated_at, admins_exempt, bot_is_moderator, report_email, report_language, report_sent_at, report_email_verified_at, report_verify_token_hash, report_verify_sent_at, report_verify_expires_at, report_manual_sent_at) FROM stdin;
1	discord	300000000000000001	Demo Community	active	2026-12-08 23:49:00.591509+00	2026-12-08 23:49:00.591509+00	t	\N	demo-reports@example.com	pl	\N	2026-12-06 10:00:00+00	\N	\N	\N	\N
2	twitch	900000001	DemoStreamer	active	2026-12-08 23:49:00.591509+00	2026-12-08 23:49:00.591509+00	t	t	\N	en	\N	\N	\N	\N	\N	\N
\.


--
-- Data for Name: service_status; Type: TABLE DATA; Schema: public; Owner: -
--

COPY public.service_status (service, seen_at) FROM stdin;
discord-bot	2026-12-07 20:00:00+00
twitch-bot	2026-12-07 20:00:00+00
\.


--
-- Name: admin_users_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.admin_users_id_seq', 1, false);


--
-- Name: bug_reports_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.bug_reports_id_seq', 2, true);


--
-- Name: channels_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.channels_id_seq', 3, true);


--
-- Name: moderation_events_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.moderation_events_id_seq', 6, true);


--
-- Name: servers_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.servers_id_seq', 2, true);


--
-- Name: admin_users admin_users_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.admin_users
    ADD CONSTRAINT admin_users_pkey PRIMARY KEY (id);


--
-- Name: admin_users admin_users_username_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.admin_users
    ADD CONSTRAINT admin_users_username_key UNIQUE (username);


--
-- Name: bot_accounts bot_accounts_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.bot_accounts
    ADD CONSTRAINT bot_accounts_pkey PRIMARY KEY (platform);


--
-- Name: bug_reports bug_reports_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.bug_reports
    ADD CONSTRAINT bug_reports_pkey PRIMARY KEY (id);


--
-- Name: channel_checks channel_checks_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.channel_checks
    ADD CONSTRAINT channel_checks_pkey PRIMARY KEY (channel_id, day);


--
-- Name: channel_rules channel_rules_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.channel_rules
    ADD CONSTRAINT channel_rules_pkey PRIMARY KEY (channel_id, category);


--
-- Name: channels channels_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.channels
    ADD CONSTRAINT channels_pkey PRIMARY KEY (id);


--
-- Name: channels channels_server_id_platform_channel_id_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.channels
    ADD CONSTRAINT channels_server_id_platform_channel_id_key UNIQUE (server_id, platform_channel_id);


--
-- Name: channels channels_server_id_slot_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.channels
    ADD CONSTRAINT channels_server_id_slot_key UNIQUE (server_id, slot);


--
-- Name: moderation_events moderation_events_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.moderation_events
    ADD CONSTRAINT moderation_events_pkey PRIMARY KEY (id);


--
-- Name: schema_migrations schema_migrations_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.schema_migrations
    ADD CONSTRAINT schema_migrations_pkey PRIMARY KEY (name);


--
-- Name: server_exempt_roles server_exempt_roles_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.server_exempt_roles
    ADD CONSTRAINT server_exempt_roles_pkey PRIMARY KEY (server_id, platform_role_id);


--
-- Name: servers servers_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.servers
    ADD CONSTRAINT servers_pkey PRIMARY KEY (id);


--
-- Name: servers servers_platform_platform_server_id_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.servers
    ADD CONSTRAINT servers_platform_platform_server_id_key UNIQUE (platform, platform_server_id);


--
-- Name: service_status service_status_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.service_status
    ADD CONSTRAINT service_status_pkey PRIMARY KEY (service);


--
-- Name: idx_bug_reports_created_at; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_bug_reports_created_at ON public.bug_reports USING btree (created_at);


--
-- Name: idx_bug_reports_server_created; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_bug_reports_server_created ON public.bug_reports USING btree (server_id, created_at DESC, id DESC);


--
-- Name: idx_bug_reports_status_created; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_bug_reports_status_created ON public.bug_reports USING btree (status, created_at DESC, id DESC);


--
-- Name: idx_rate_limits_bucket_hit_at; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_rate_limits_bucket_hit_at ON public.rate_limits USING btree (bucket, hit_at DESC);


--
-- Name: idx_rate_limits_hit_at; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_rate_limits_hit_at ON public.rate_limits USING btree (hit_at);


--
-- Name: idx_servers_removed_updated_at; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_servers_removed_updated_at ON public.servers USING btree (updated_at) WHERE (status = 'removed'::public.server_status);


--
-- Name: idx_servers_report_verify_token_hash; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_servers_report_verify_token_hash ON public.servers USING btree (report_verify_token_hash) WHERE (report_verify_token_hash IS NOT NULL);


--
-- Name: idx_servers_unverified_report_expires; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_servers_unverified_report_expires ON public.servers USING btree (report_verify_expires_at) WHERE ((status = 'active'::public.server_status) AND (report_email_verified_at IS NULL) AND (report_verify_expires_at IS NOT NULL));


--
-- Name: moderation_events_channel_action_id_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX moderation_events_channel_action_id_idx ON public.moderation_events USING btree (channel_id, action, id DESC);


--
-- Name: moderation_events_channel_author_created_at_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX moderation_events_channel_author_created_at_idx ON public.moderation_events USING btree (channel_id, author_platform_id, created_at DESC) WHERE (author_platform_id IS NOT NULL);


--
-- Name: moderation_events_channel_category_id_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX moderation_events_channel_category_id_idx ON public.moderation_events USING btree (channel_id, category, id DESC);


--
-- Name: moderation_events_channel_id_created_at_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX moderation_events_channel_id_created_at_idx ON public.moderation_events USING btree (channel_id, created_at DESC);


--
-- Name: moderation_events_channel_id_id_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX moderation_events_channel_id_id_idx ON public.moderation_events USING btree (channel_id, id DESC);


--
-- Name: moderation_events_channel_platform_id_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX moderation_events_channel_platform_id_idx ON public.moderation_events USING btree (channel_id, platform_channel_id, id DESC);


--
-- Name: moderation_events_channel_wrong_id_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX moderation_events_channel_wrong_id_idx ON public.moderation_events USING btree (channel_id, id DESC) WHERE is_wrong;


--
-- Name: moderation_events_is_wrong_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX moderation_events_is_wrong_idx ON public.moderation_events USING btree (id DESC) WHERE is_wrong;


--
-- Name: moderation_events_unstripped_created_at_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX moderation_events_unstripped_created_at_idx ON public.moderation_events USING btree (created_at) WHERE ((content IS NOT NULL) OR (author_platform_id IS NOT NULL) OR (author_name IS NOT NULL));


--
-- Name: moderation_events_wrong_marked_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX moderation_events_wrong_marked_idx ON public.moderation_events USING btree (marked_wrong_at DESC NULLS LAST, id DESC) WHERE is_wrong;


--
-- Name: admin_users admin_users_set_updated_at; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER admin_users_set_updated_at BEFORE UPDATE ON public.admin_users FOR EACH ROW EXECUTE FUNCTION public.set_updated_at();


--
-- Name: bot_accounts bot_accounts_set_updated_at; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER bot_accounts_set_updated_at BEFORE UPDATE ON public.bot_accounts FOR EACH ROW EXECUTE FUNCTION public.set_updated_at();


--
-- Name: bug_reports bug_reports_set_updated_at; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER bug_reports_set_updated_at BEFORE UPDATE ON public.bug_reports FOR EACH ROW EXECUTE FUNCTION public.set_updated_at();


--
-- Name: channel_rules channel_rules_set_updated_at; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER channel_rules_set_updated_at BEFORE UPDATE ON public.channel_rules FOR EACH ROW EXECUTE FUNCTION public.set_updated_at();


--
-- Name: channels channels_set_updated_at; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER channels_set_updated_at BEFORE UPDATE ON public.channels FOR EACH ROW EXECUTE FUNCTION public.set_updated_at();


--
-- Name: servers servers_set_updated_at; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER servers_set_updated_at BEFORE UPDATE ON public.servers FOR EACH ROW EXECUTE FUNCTION public.set_updated_at();


--
-- Name: bug_reports bug_reports_server_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.bug_reports
    ADD CONSTRAINT bug_reports_server_id_fkey FOREIGN KEY (server_id) REFERENCES public.servers(id) ON DELETE CASCADE;


--
-- Name: channel_checks channel_checks_channel_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.channel_checks
    ADD CONSTRAINT channel_checks_channel_id_fkey FOREIGN KEY (channel_id) REFERENCES public.channels(id) ON DELETE CASCADE;


--
-- Name: channel_rules channel_rules_channel_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.channel_rules
    ADD CONSTRAINT channel_rules_channel_id_fkey FOREIGN KEY (channel_id) REFERENCES public.channels(id) ON DELETE CASCADE;


--
-- Name: channels channels_server_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.channels
    ADD CONSTRAINT channels_server_id_fkey FOREIGN KEY (server_id) REFERENCES public.servers(id) ON DELETE CASCADE;


--
-- Name: moderation_events moderation_events_channel_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.moderation_events
    ADD CONSTRAINT moderation_events_channel_id_fkey FOREIGN KEY (channel_id) REFERENCES public.channels(id) ON DELETE CASCADE;


--
-- Name: server_exempt_roles server_exempt_roles_server_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.server_exempt_roles
    ADD CONSTRAINT server_exempt_roles_server_id_fkey FOREIGN KEY (server_id) REFERENCES public.servers(id) ON DELETE CASCADE;


--
-- PostgreSQL database dump complete
--

\unrestrict q6FfEwQ2WpXgCNPBkgviVxxIqGOfgiexe255Qejowqze9aeOkZd6684OXS0vpLE

