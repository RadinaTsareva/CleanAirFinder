# Use of AI

I used an AI coding assistant to help build CleanAirFinder, a Laravel app that imports and compares EEA air-quality data. It helped me implement parts of the ingestion workflow, comparison logic, tests, and deployment troubleshooting. Before coding, I manually tested the EEA API and analyzed the available datasets so I could check the assistant’s assumptions against the source data.

I corrected its work when it treated E1a and operational E2a data as interchangeable, and when its deployment diagnosis missed that Railway’s start command bypassed the Apache startup script. My workflow is to clarify the requirements, verify the data and methodology myself, use AI to draft or improve focused changes, then review the code and run the relevant tests before relying on the result.

For a future task, I would consider using a different AI assistant. Claude seems better organized to me, but I used the tool available to me because I did not have a paid Claude plan. I also had to correct the assistant when it sometimes replied in Russian even though I was communicating in Bulgarian. Building a fully working production system taught me more about where AI can help and where careful human review is essential. If I started this project again, I would document the initial plan more thoroughly and work through it in clearer, more structured stages.
