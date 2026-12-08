-- Add Spam & scams moderation category alongside racism, harassment and profanity.
ALTER TYPE moderation_category ADD VALUE IF NOT EXISTS 'scam';
