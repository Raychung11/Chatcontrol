-- AiServe Shared WhatsApp Inbox - Phase 68 migration
-- ChatGPT (OpenAI) as a second AI choice.
--
-- companies.ai_provider already allows 'claude' and 'openai' (phase 6).
-- This adds a place for a workspace's own OpenAI key, kept apart from its
-- Anthropic key so switching back and forth doesn't lose either one.
-- It only adds an empty column; no existing row is changed.

ALTER TABLE companies
  ADD COLUMN ai_openai_key VARCHAR(255) DEFAULT NULL AFTER ai_api_key;
