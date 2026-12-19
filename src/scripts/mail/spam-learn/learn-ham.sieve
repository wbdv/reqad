# IMAPSieve (scripts/update/setup_spam_learning.sh): a message was moved or
# copied OUT of the spam folder - SpamAssassin learns it as not spam, unless it
# went to the trash or the other spam folder.
require ["vnd.dovecot.pipe", "copy", "environment", "variables", "vnd.dovecot.imapsieve"];

if environment :matches "vnd.dovecot.mailbox-to" "*" {
    set "to" "${1}";
}
if string :comparator "i;ascii-casemap" ["${to}"] ["spam", "Junk", "Trash", "Deleted Messages", "Deleted Items",
        "INBOX.spam", "INBOX.Junk", "INBOX.Trash", "INBOX.Deleted Messages", "INBOX.Deleted Items"] {
    stop;
}
pipe :copy "reqad-sa-learn" ["ham"];
