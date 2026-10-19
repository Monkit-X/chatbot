-- 020_bot_model_selection.sql: Add AI model selection to bots table

ALTER TABLE `bots`
ADD COLUMN `model` VARCHAR(100) NOT NULL DEFAULT 'qwen3:1.7b' AFTER `system_prompt`;
