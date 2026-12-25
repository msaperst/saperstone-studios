// Shared license wording for single-album and collection download dialogs.
function downloadTermsMessage() {
    return '<em class="fa fa-exclamation-triangle"></em> By downloading the selected files, you are agreeing to the right to copy, display, reproduce, enlarge and distribute said photographs taken by the Photographer in connection with the Services and in connection with the publication known as Saperstone Studios for personal use, and any reprints or reproductions, or excerpts thereof; all other rights are expressly reserved by and to Photographer.<br/><br/>While usage in accordance with above policies of selected files on public social media sites and personal websites for non-profit purposes is acceptable, any use of selected files in any publication, display, exhibit or paid medium are not permitted without express consent from Photographer.<br/><br/>Please note that only images you have expressly purchased rights to will be downloaded, even if additional images were selected for this download.';
}

/**
 * Consistent rights summary across individual and collection downloads.
 * Values come from a server-authorized preview; they are rendered as text.
 */
function downloadPermissionSummary(preview, scope) {
    const total = Number(preview.total);
    const eligible = Number(preview.eligible);
    const kind = scope === 'collection' ? 'this collection' :
        scope === 'selected' ? 'your selection' : 'this album';
    return 'You may download ' + eligible + ' of ' + total +
        ' ' + (total === 1 ? 'photo' : 'photos') + ' in ' + kind + '.';
}
