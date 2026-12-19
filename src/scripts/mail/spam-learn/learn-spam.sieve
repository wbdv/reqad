# IMAPSieve (scripts/update/setup_spam_learning.sh): a message was moved or
# copied INTO the spam folder - SpamAssassin learns it as spam for the account.
require ["vnd.dovecot.pipe", "copy", "environment", "variables", "vnd.dovecot.imapsieve"];

if environment :matches "vnd.dovecot.mailbox-from" "*" {
    set "from" "${1}";
}
# between the two spam folders (spam / an old Junk) it was spam already
if string :comparator "i;ascii-casemap" ["${from}"] ["spam", "Junk", "INBOX.spam", "INBOX.Junk"] {
    stop;
}
pipe :copy "reqad-sa-learn" ["spam"];
