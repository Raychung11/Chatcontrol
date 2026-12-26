-- Phase 66: undo phone numbers wrongly saved as WhatsApp LIDs.
-- An inbound event with addressingMode "lid" but a phone remoteJid used to
-- stamp the phone digits into contacts.wa_lid. Replies to those contacts
-- went to "<phone>@lid" and never arrived, and broadcasts skipped them.
-- A real LID never equals the contact's own phone number, so clear those.
UPDATE contacts
   SET wa_lid = NULL
 WHERE wa_lid IS NOT NULL
   AND wa_lid <> ''
   AND wa_lid = wa_id;
