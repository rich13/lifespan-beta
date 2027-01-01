<div class="modal fade" id="echoQuestionModal" tabindex="-1" aria-labelledby="echoQuestionModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <form id="echoQuestionForm">
                <div class="modal-header">
                    <h5 class="modal-title" id="echoQuestionModalLabel">Answer this question</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="mb-3" id="echoQuestionText"></p>
                    <p class="text-muted small mb-3" id="echoQuestionHint">A year is enough. Add a month and day if you know them.</p>
                    <p class="mb-3 d-none" id="echoQuestionBlocked">You can open this span, but you cannot save an answer here.</p>
                    <p class="mb-0 d-none" id="echoQuestionSpanWrap">
                        <a href="#" id="echoQuestionSpanLink">Open this span</a>
                    </p>
                    <div class="row g-2" id="echoQuestionDateFields">
                        <div class="col-4">
                            <label class="form-label" for="echoQuestionDay">Day</label>
                            <input type="number" class="form-control" id="echoQuestionDay" name="start_day" min="1" max="31" placeholder="DD">
                        </div>
                        <div class="col-4">
                            <label class="form-label" for="echoQuestionMonth">Month</label>
                            <input type="number" class="form-control" id="echoQuestionMonth" name="start_month" min="1" max="12" placeholder="MM">
                        </div>
                        <div class="col-4">
                            <label class="form-label" for="echoQuestionYear">Year</label>
                            <input type="number" class="form-control" id="echoQuestionYear" name="start_year" min="1" max="2100" placeholder="YYYY">
                        </div>
                    </div>
                    <div id="echoQuestionPlaceFields" class="d-none">
                        <label class="form-label" for="echoQuestionPlaceName">Place</label>
                        <input type="text" class="form-control" id="echoQuestionPlaceName" autocomplete="off">
                        <input type="hidden" id="echoQuestionPlaceId">
                        <div id="echoQuestionPlaceResults" class="list-group echo-question-place-results d-none"></div>
                    </div>
                    <div class="invalid-feedback d-block d-none" id="echoQuestionError"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-primary d-none" id="echoQuestionStill">I still live there</button>
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary" id="echoQuestionSave">Save</button>
                </div>
            </form>
        </div>
    </div>
</div>
