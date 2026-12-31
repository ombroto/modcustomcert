<?php
// This file is part of the customcert module for Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Strings for component 'customcertelement_tte', language 'en'.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

$string['apicredentialsmissing'] = 'The TTE service username or password has not been set by the site administrator.';
$string['apifailaccount'] = 'The signing service turned the request away before it reached your passphrase. This usually means the API account configured for this site needs attention, but the same answer has other meanings, so please report it rather than retyping your passphrase. ({$a})';
$string['apifailrefused'] = 'The signing service refused this request for a reason that is not your passphrase. Please report this to the site administrator. ({$a})';
$string['apifailservice'] = 'The signing service could not complete the request. This is a problem at the service, not with your passphrase - please try again later. ({$a})';
$string['apifailunknown'] = 'The signing service refused the request and did not say why. If your passphrase is correct, please report this rather than trying repeatedly. ({$a})';
$string['apifailwrongpassphrase'] = 'The signing service did not accept that passphrase. ({$a})';
$string['apipassword'] = 'API password';
$string['apipassword_desc'] = 'The Basic Auth password for the TTE signing service account.';
$string['apisettingsheading'] = 'TTE signing service connection';
$string['apisettingsheading_desc'] = 'These settings are shared by every TTE element on every certificate template on this site.';
$string['apiurl'] = 'API base URL';
$string['apiurl_desc'] = 'The base URL of the TTE signing service, e.g. http://10.118.0.37';
$string['apiusername'] = 'API username';
$string['apiusername_desc'] = 'The Basic Auth username for the TTE signing service account.';
$string['eventcertificatesigned'] = 'TTE certificate signed';
$string['eventcertificatesignfailed'] = 'TTE certificate signing failed';
$string['eventpassphrasecheckfailed'] = 'TTE passphrase could not be checked';
$string['eventpassphraserejected'] = 'TTE passphrase refused';
$string['eventpassphraseverified'] = 'TTE passphrase accepted';
$string['eventsigneraccessdenied'] = 'TTE passphrase link opened by the wrong account';
$string['eventsigneruserset'] = 'TTE signing account set';
$string['signednotfound'] = 'Certificate not found, or no longer valid';
$string['signeruser'] = 'Signing account (email or username)';
$string['signeruser_help'] = 'The Moodle account the signing official will log in with. Type their email address or their username and press the check button to confirm you have the right person. The link only works for this account; what is stored is the account itself, not the text typed here, so it keeps working if their email address later changes.';
$string['signeruserambiguous'] = 'More than one account answers to that. Use the username instead of the email address.';
$string['signeruserbound'] = 'Passphrase link reserved for: {$a}';
$string['signerusercannotlogin'] = 'That account cannot log in at all, so it cannot sign. Ask the site administrator to check its authentication method.';
$string['signerusercheck'] = 'Check account';
$string['signeruserdeleted'] = 'That account has been deleted and can no longer sign.';
$string['signeruserfound'] = 'Account found: {$a}';
$string['signeruserguest'] = 'The guest account cannot be a signing official.';
$string['signeruserlocked'] = 'The signing account is fixed because a passphrase has already been accepted for it: {$a}. If a different official must sign, use \'Release the signing account\' on the passphrase status panel below - the account can then be changed, and whoever signs next proves their own passphrase.';
$string['signeruserrelease'] = 'Release the signing account';
$string['signeruserreleaseconfirm'] = 'Release the signing account on this element? The record that a passphrase was accepted for it is discarded and a new link is issued, so the official has to supply their passphrase again. Any signing session running right now will stop signing this element. Certificates already signed are not affected.';
$string['signeruserreleased'] = 'The signing account has been released. It can be changed now, and a fresh link has been issued; whoever signs next has to supply their own passphrase.';
$string['signeruserlookupratelimited'] = 'Too many accounts have been looked up from here in the last hour. Please wait a little and try again.';
$string['signerusernotset'] = 'No signing account has been set yet. The passphrase link will not open for anyone until one is.';
$string['signerusernotsetlink'] = 'This link cannot be opened by anyone yet, because no signing account has been set for it.';
$string['signerusersuspended'] = 'That account is suspended and cannot log in to sign.';
$string['signeruserunconfirmed'] = 'That account has never been confirmed, so it cannot log in to sign.';
$string['signeruserunknown'] = 'No account on this site has that email address or username.';
$string['signernoaccountset'] = 'No signing account has been set for this link, so it cannot be opened. Please ask whoever sent it to you to set one.';
$string['signerwrongaccount'] = 'The account you are signed in with is not the signing official for this link. Sign out and sign in again with the account the link was issued to.';
$string['signerwrongaccountlogout'] = 'Sign out and return to this link';
$string['privacy:metadata:signer'] = 'Which Moodle account may supply the signing passphrase for a certificate element.';
$string['privacy:metadata:signer:attempts'] = 'How many times a passphrase supplied through this link has been refused.';
$string['privacy:metadata:signer:lastfailurehttp'] = 'The HTTP status the signing service answered that attempt with.';
$string['privacy:metadata:signer:lastfailurecode'] = 'The numeric code the signing service gave for that attempt.';
$string['privacy:metadata:signer:lastfailure'] = 'The error code of the most recently refused passphrase attempt.';
$string['privacy:metadata:signer:status'] ='Whether a passphrase has been supplied and accepted for this element.';
$string['privacy:metadata:signer:timemodified'] = 'The time this signing record was last changed.';
$string['privacy:metadata:signer:timeverified'] = 'The time the passphrase was accepted by the signing service.';
$string['privacy:metadata:signer:userid'] = 'The account allowed to open the passphrase link for this element and sign with it.';
$string['privacy:metadata:issuestate'] = 'One row per issued certificate whose signing chain has closed, kept so that a certificate already delivered to a learner stays valid no matter how the template is edited afterwards.';
$string['privacy:metadata:issuestate:issueid'] = 'The issued certificate this is about, which identifies the learner it belongs to.';
$string['privacy:metadata:issuestate:completed'] = 'Whether every official the template named has signed it.';
$string['privacy:metadata:issuestate:legacy'] = 'Whether the chain closed before signatures were logged, so the document is the only evidence of it.';
$string['privacy:metadata:issuestate:completedtime'] = 'When the last official signed, as far as it can be known.';
$string['privacy:metadata:signature'] = 'One row per signature attempt on an issued certificate, kept as the record of who signed it and in what order. These rows are what decides whether a certificate counts as fully signed, so they are not removed when a user is erased.';
$string['privacy:metadata:signature:documentid'] = 'The document id the signing service reported, when it reported one.';
$string['privacy:metadata:signature:elementid'] = 'The certificate element that was signed, which identifies the signing official.';
$string['privacy:metadata:signature:issueid'] = 'The issued certificate that was signed, which identifies the learner it belongs to.';
$string['privacy:metadata:signature:nik'] = 'The NIK of the signing official, as named on the certificate element at the time of signing.';
$string['privacy:metadata:signature:httpcode'] = 'The HTTP status the signing service answered a failed attempt with.';
$string['privacy:metadata:signature:apicode'] = 'The numeric code the signing service gave for a failed attempt.';
$string['privacy:metadata:signature:userid'] = 'The Moodle account that signed the certificate or tried to.';
$string['privacy:metadata:signature:reason'] = 'The error code recorded when the signature did not happen.';
$string['privacy:metadata:signature:signorder'] = 'The place this signature holds in the signing chain, counting from one.';
$string['privacy:metadata:signature:status'] = 'Whether this signature was applied or refused.';
$string['privacy:metadata:signature:tampilan'] = 'Whether the signature was stamped visibly on the certificate or applied invisibly.';
$string['privacy:metadata:signature:timecreated'] = 'The time this signature was attempted.';
$string['privacy:metadata:core_files'] = 'The certificate as it has been signed so far, kept for each issued certificate so that the next signing official extends the signatures already applied rather than replacing them. It is kept whether the signing chain is partial or complete.';
$string['privacy:metadata:core_message'] = 'The message telling a signing official how many certificates are waiting for their signature, and in which activities.';
$string['privacy:metadata:preference:signernotice'] = 'When this signing official was last told about the certificates waiting for them, and how many that message counted, so that they are not told the same thing every day.';
$string['privacy:path:signedcertificate'] = 'Signed certificates';
$string['insecuretransport'] = 'The signing service is configured over plain HTTP. Every signing request carries the Basic Auth password and the passphrase of the signing official in readable form, so anyone able to observe this network segment can collect them. Use an HTTPS address for this endpoint.';
$string['nik'] = 'Signer NIK';
$string['nikinvalid'] = 'The NIK must be exactly 16 digits, with no spaces or other characters.';
$string['niklocked'] = 'The NIK is fixed because a passphrase link has already been issued for this signer. If a different official must sign, add a new TTE element for them rather than changing this one, so the record of who signed stays accurate.';
$string['nik_help'] = 'The NIK (Indonesian national ID number) of the official whose registered electronic certificate will be used to sign this certificate.';
$string['passphrase'] = 'Signer passphrase';
$string['passphrase_help'] = 'The passphrase for the signer\'s electronic certificate, as registered with the TTE signing service.';
$string['passphraseintro'] = 'Enter the passphrase for your electronic certificate. It is checked against the TTE signing service, and your browser then uses it to sign the certificates waiting for you on this element, one at a time. It is never stored: this page keeps no copy of it, and you type it again at your next signing session. This link keeps working, because it is how you come back to this queue.';
$string['passphraselinkinvalid'] = 'This link is no longer usable. Ask whoever sent it to you to generate a new one.';
$string['passphraselinkregenerated'] = 'A new passphrase link has been generated. The previous link no longer works.';
$string['passphraselinkvalidupto'] = 'Link for the signing official, valid until {$a}:';
$string['passphrasenotverified'] = 'The TTE signer passphrase has not been verified yet. Ask the signing official to open the passphrase link before issuing certificates.';
$string['passphrasenotverifiedyet'] = 'Not verified yet';
$string['passphrasepagetitle'] = 'Sign the certificates waiting for you';
$string['passphraseregenerate'] = 'Generate a new link';
$string['passphrasesaveelementfirst'] = 'Save this element first - the passphrase link appears once it exists.';
$string['passphrasetoomanychecks'] = 'You have checked a passphrase too many times in the last hour. Each check is a real request to the signing service, so they are limited. Please wait and try again later.';
$string['passphraseattemptsleft'] = 'You have {$a} attempt(s) left before this link stops working.';
$string['passphraselastfailurecode'] = 'service code {$a}';
$string['passphraselastfailure'] = 'Last attempt failed on {$a->when} ({$a->reason}).';
$string['passphraserejected'] = 'The signing service did not accept that passphrase. Check that it is the passphrase belonging to the registered NIK, and try again.';
$string['passphrasestatus'] = 'Passphrase status';
$string['passphrasestatus_help'] = 'The signing official supplies their own passphrase through the link shown here, so it never passes through the person designing this certificate. The passphrase is never stored: it is checked against the signing service and then discarded, and the official supplies it again each time they sign. The link has an expiry date, but keeps working after a passphrase has been accepted, because it is also how the official reaches their signing queue.';
$string['passphrasetemplate'] = 'Certificate template:';
$string['passphraseverifiedon'] = 'Verified - {$a}';
$string['cannotaddsignedchain'] = 'This template already has signed certificates, so another signing official cannot be added. Adding one would reopen every certificate that has already been signed and ask for a signature on a document learners are already holding. Create a new template for the new chain.';
$string['certificatepreview'] = 'Certificate preview';
$string['pluginname'] = 'TTE (electronic signature)';
$string['previewcertificatealt'] = 'Certificate preview';
$string['previewratelimited'] = 'This preview has been opened too many times in the last hour. Please wait a little and try again.';
$string['previewplaceholder'] = 'TTE';
$string['reason_awaitingdownload'] = 'The service has signed this certificate and the signed document has not reached this site yet. It has not been signed twice and nothing more is needed from you: trying again asks the service for the document, never for another signature. If it is still here tomorrow, tell the site administrator.';
$string['reason_alreadysigned'] = 'Your signature is already on this certificate. There is nothing left for you to do with it.';
$string['reason_issuenotsignable'] = 'This certificate can no longer be signed with this signature. Ask the person who set up the certificate to check its template.';
$string['reason_nopartialdocument'] = 'The document the previous official signed cannot be found, so there is nothing to add your signature to. Ask the site administrator to look for it before you try again.';
$string['reason_passphraserejected'] = 'The signing service did not accept your passphrase on this certificate. Check that it is the passphrase belonging to your registered NIK. Trying again with the same one will not help.';
$string['reason_predecessorunsigned'] = 'An official earlier in the signing order has not signed this certificate yet. It comes back to your queue as soon as they have, so leave it for now.';
$string['reason_signauthfailed'] = 'The signing service turned the request away before it reached your passphrase, so nothing was signed and nothing is wrong with what you typed. This is a setting on this site rather than anything you can fix - ask the site administrator to check the TTE service settings.';
$string['reason_signernotbound'] = 'This certificate is not yours to sign. Check that you are signed in with the account the signing link was issued to.';
$string['reason_unknown'] = 'This certificate could not be signed, and the signing service gave a reason this site does not recognise. Please tell the site administrator, who can find the details in the signing log.';
$string['reason_signernotverified'] = 'The signing service has not accepted your passphrase. Type it again on this page, and ask the site administrator for a new link if it keeps being refused.';
$string['reason_signfailed'] = 'Signing this certificate failed at the signing service. Nothing is wrong with your passphrase. It is worth trying again in a few minutes, and worth telling the site administrator if it keeps happening.';
$string['reason_signinginprogress'] = 'This certificate is being signed right now. Wait a moment and try again.';
$string['reason_signrefusedunknown'] = 'The signing service refused this certificate without saying why. This often clears on its own, so it has been tried again; if it is still here, tell the site administrator.';
$string['reason_signrequestrefused'] = 'The signing service refused this certificate, for a reason that is not your passphrase. Trying again is unlikely to help - please tell the site administrator.';
$string['reason_signservicefailed'] = 'The signing service could not complete this certificate. The fault is at the service rather than with your passphrase, so it has been tried again; if it is still here, leave it and come back later.';
$string['reason_signtransportfailed'] = 'This site could not reach the signing service for this certificate. Nothing was signed and nothing was spent, so it has been tried again; if it is still here, the service is probably down.';
$string['reason_toomanyfailures'] = 'Too many signing attempts have failed on this signature within the last hour, so signing with it is paused for the rest of the hour. This says nothing about your passphrase. Wait until the hour is up and open this page again; nothing already signed is affected.';
$string['redaksi'] = 'Redaksi';
$string['redaksi_help'] = 'The introductory message shown to the signing official on the passphrase page, explaining what they are being asked to sign. Leave blank to show no message.';
$string['taskunboundbacklog'] = '{$a->certificates} certificate(s) are waiting behind {$a->elements} signing element(s) that have no signing account set. Nobody can sign them and no official is told about them until an account is set on each of those elements.';
$string['reminderdays'] = 'Days between reminders to signing officials';
$string['reminderdays_desc'] = 'A signing official is messaged as soon as their queue holds more certificates than the last message counted. If nothing new has arrived, they are reminded again only after this many days, for as long as certificates are still waiting. Values below 1 are ignored and 7 is used instead. When the message goes out each day is set in the scheduled task "Notify signing officials of waiting certificates".';
$string['messageprovider:signerqueue'] = 'Certificates waiting for your signature';
$string['privacy:metadata'] = 'The TTE plugin records which Moodle account signs each certificate element, whether that account has had a passphrase accepted by the signing service, and the link that account uses to reach its signing queue. It also keeps each issued certificate as it has been signed so far, and tells the signing official how many are waiting for them. The passphrase itself is never stored, in the database, the session or anywhere else.';
$string['signtext'] = 'Signature text';
$string['signtext_help'] = 'The line of information the signing service prints with the visible signature, for example the name and title of the signing official. Leave it empty to let the service decide what to show.';
$string['signtimeout'] = 'Signing timeout (seconds)';
$string['signtimeout_desc'] = 'How long to wait for the signing service before giving up. A request that is still running after this is abandoned, so the person signing gets an error instead of a page that never finishes.'
    . ' Keep this below the timeout of any proxy or load balancer in front of this site - typically 60 seconds. Whichever gives up first is the one the official hears from, and a proxy answers with an error page rather than with a reason this plugin can explain.'
    . ' Values below 5 are ignored and 50 is used instead.';
$string['signauthfailed'] = 'The TTE service turned the request away before it reached your passphrase, so nothing could be signed. The most likely cause is the API account configured for this site, but this answer has been seen carrying other meanings too - please ask the site administrator to check the TTE service settings and quote the details below. This is not a problem with your passphrase. Details: {$a}';
$string['signfailed'] = 'Signing the certificate via the TTE service failed: {$a}';
$string['signrefusedunknown'] = 'The TTE service refused to sign the certificate and did not say why. Please report these details to the site administrator: {$a}';
$string['signrequestrefused'] = 'The TTE service refused to sign the certificate, for a reason that is not the passphrase. Please report these details to the site administrator: {$a}';
$string['signservicefailed'] = 'The TTE service could not complete the signing request. This is a problem at the service rather than with the passphrase, so it is worth trying again later. Details: {$a}';
$string['signerqueueactivity'] = '{$a->course}, {$a->activity}: {$a->count}';
$string['signerqueuelink'] = 'Open your signing queue whenever you are ready:';
$string['signerqueuelinkname'] = 'Open the signing queue';
$string['signerqueuemessage'] = 'Certificates waiting for your electronic signature: {$a}. They are in these activities:';
$string['signerqueuemore'] = 'and {$a} more activities';
$string['signerqueueoutro'] = 'There is no deadline in this message. Signing is done on the signing page linked below, where you type your passphrase yourself each time. Learners receive their finished certificate only when all of its signatures are complete.';
$string['signerqueuesubject'] = 'Certificates waiting for your signature: {$a}';
$string['signingallactivities'] = 'All activities';
$string['signingalllink'] = 'Open the signing official\'s full queue, across every activity:';
$string['signingoutcomeallsigned'] = 'Done. Every certificate has been signed.';
$string['signingoutcomenonesigned'] = 'Nothing was signed.';
$string['signingoutcomepartial'] = 'Finished, but not everything was signed.';
$string['signingfilter'] = 'Activity';
$string['signinggatewaytimeout'] = 'The signing service took too long to answer, and the connection was cut off while waiting for it. Wait a few minutes and try again.'
    . ' Nothing was signed.';
$string['signinghttpsrequired'] = 'Certificates can only be signed over a secure (https) connection, because your passphrase travels with every signing request. This site is reached over plain http, so signing is switched off here. Ask the site administrator to move the site to https.';
$string['signingintro'] = 'These certificates are waiting for your electronic signature. Type the passphrase of your electronic certificate once, and this page signs them one by one. Your passphrase is not stored anywhere: it is held only by this page, for as long as it is open.';
$string['signingitemfailed'] = '{$a->learnername}: {$a->reason}';
$string['signinginterrupted'] = 'The connection was lost before the answer arrived. This certificate may well have been signed anyway, so do not sign it again:'
    . ' reload this page and it will show what is still waiting for you.';
$string['signinginterruptedslow'] = 'The signing service took too long to answer, and the connection was cut off while waiting for it. This certificate may well have been signed'
    . ' anyway, so do not sign it again: reload this page and it will show what is still waiting for you.';
$string['signingkeeptabopen'] = 'Keep this tab open until signing has finished. If you close it or leave this page, the certificates already signed stay signed and the rest go back into your queue for next time.';
$string['signingnetworkfailed'] = 'This site could not be reached, so this certificate was not signed. It stays in your queue.';
$string['signingneedsjs'] = 'Signing needs JavaScript, which is switched off in this browser. The start button stays disabled until it is on, so that your passphrase is never sent anywhere it would not be used. Switch JavaScript on for this site and reload the page.';
$string['signingmorequeued'] = 'More certificates became ready for you while you were signing: {$a->count}. Reload this page to sign them.';
$string['signingnothingtosign'] = 'No certificates are waiting for your signature right now.';
$string['signingpagetitle'] = 'Sign certificates';
$string['signingpostrequired'] = 'A signing request must be sent as a POST.';
$string['signingprogress'] = '{$a->done} of {$a->total}';
$string['signingretrying'] = 'The signing service failed on some certificates. Trying them again in a moment: {$a->count}.';
$string['signingstart'] = 'Start signing';
$string['signingsummaryuncertain'] = 'Uncertain: {$a->count}. Those requests were cut off before the answer came back, so they may or may not have been signed - reload this page to see which are still waiting.';
$string['signingsummary'] = 'Signed: {$a->signed}. Not signed: {$a->failed}. Still waiting: {$a->pending}.';
$string['signingtotal'] = 'Certificates waiting for your signature: {$a}';
$string['signingunknownaction'] = 'That is not something the signing session knows how to do.';
$string['signingverified'] = 'Your passphrase has been accepted. Signing has started - keep this tab open.';
$string['signingverifying'] = 'Checking your passphrase with the signing service...';
$string['signingwaiting'] = 'Waiting for another signing request on this certificate to finish.';
$string['signtransportfailed'] = 'Could not reach the TTE signing service.';
$string['statusheading'] = 'Signature';
$string['statuspartial'] = 'Signed by {$a->signed} of {$a->total}';
$string['statuspreview'] = 'Preview - not signed';
$string['statussigned'] = 'Signed';
$string['tampilan'] = 'Signature appearance';
$string['tampilaninvisible'] = 'Invisible';
$string['tampilanvisible'] = 'Visible';
$string['tasknotifysigners'] = 'Notify signing officials of waiting certificates';
$string['tokenexpirydays'] = 'Passphrase link lifetime (days)';
$string['tokenexpirydays_desc'] = 'How many days a passphrase link stays valid after it is issued.';
$string['verifynotsigned'] = 'Registered, but not yet signed electronically - not yet valid';
$string['verifynotsigned_help'] = 'This code belongs to a real certificate, but the officials named on it have not all signed it yet. Until they have, there is no legally valid document behind this code.';
$string['verifysigneddocument'] = 'View the signed document';
$string['verifytls'] = 'Verify the service certificate';
$string['verifytls_desc'] = 'When the signing service is reached over HTTPS, check that the certificate really belongs to that address. Turning this off leaves the connection encrypted but unauthenticated, which means anyone able to answer for that address can collect the signing passphrase. Switch it off only for a service using a self-signed certificate, and prefer installing that certificate on this server instead.';
$string['watermarkbanner'] = 'BELUM DITANDATANGANI SECARA ELEKTRONIK — DOKUMEN INI BUKAN SERTIFIKAT SAH';
$string['watermarkpreview'] = 'PREVIEW';
