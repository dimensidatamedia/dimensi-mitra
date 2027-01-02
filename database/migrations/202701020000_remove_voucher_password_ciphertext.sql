-- Voucher passwords are delivered once to the creator and are not needed for later application workflows.
-- Remove the obsolete encrypted copy from existing installations.
ALTER TABLE vouchers DROP COLUMN password_ciphertext;
