# Lecture Studio · Startup law

## One-file shortcut

Run `python3 Lecture-Studio.zip` on macOS/Linux or `py Lecture-Studio.zip` on Windows from the folder containing the ZIP. This unpacks the reviewed publication beside the archive and checks it against the bundled bytes. It needs only Python, with no downloads or API calls. You can also unzip normally to read the files. This shortcut does not rerun the models.

## Read this lecture

Open `results/Study-guide.pdf` or `results/Study-guide.html`. The HTML works offline. Select the original recording in the local audio control, then choose a timestamp. Answers open on demand. The recording is not bundled. The Word edition is editable and may paginate differently with local fonts. The PDF is the layout reference.

`results/Review.pdf` is a one-page revision sheet. `results/Flashcards.csv` contains 21 cards. `results/edition.json` contains reviewed English notes, timing metadata and the recording's SHA-256 hash. It contains no raw transcript. This is an edited publication based on local Whisper transcription, additional multilingual checking and editorial research. A paid generation attempt returned an exhausted balance. The automated writing and review stages were tested with mock responses.

## Recreate the exact content without a model or API key

Extract the entire zip to a writable folder. Open a terminal there. Use Python 3.11.

On macOS or Linux

```sh
python3 -m venv .venv
source .venv/bin/activate
```

On Windows in Command Prompt

```bat
py -3.11 -m venv .venv
.venv\Scripts\activate.bat
```

Then on either platform

```sh
python -m pip install -r studio/render-requirements.txt
python replay.py
```

The first installation needs internet. Replay works offline after installation. To check the audio identity as well, run `python replay.py "original.m4a"`. The files go into `recreated`. The script reports binary differences. Library and platform changes can affect file metadata. The bundled originals always give the exact reviewed edition.

## Process another lecture

Install the full dependencies in the same virtual environment.

```sh
python -m pip install -r studio/requirements.txt
python main.py "lecture.m4a" --subject Law --out my-law --transcribe
python main.py "lecture.m4a" --subject Law --out my-law --brief
```

Transcription runs locally using faster-whisper on CPU. The first run downloads the model. Use `--asr small` on limited hardware, or `--spoken auto` for other languages. Output notes target English. Mixed-language passages need review. The alternative `--cpp models/ggml-base.en.bin` requires an installed whisper-cli, FFmpeg and your own model. Use identical ASR settings for repeat commands on one output folder. Each distinct lecture needs its own folder.

Inputs include audio/video, DOCX paragraphs, UTF-8 plain text, supported embedded recordings in PPTX/PPSX slide order, and timestamped transcript JSON. Audio slide timestamps refer to the concatenated clips. Slide animations and playback timing are not reconstructed. Review `asr-review.json` for repeated phrases, language switches and gaps. Retain the source separately. Automatic checks cannot establish that every word was recognized.

### Automatic writing through OpenAI

Create a local .env in the directory where you run the command, with only your own OPENAI_API_KEY value. Keep this file private. Only --generate sends transcript content to the OpenAI API. It can incur usage charges. The first tokenizer download also needs a network connection.

```sh
python main.py "lecture.m4a" --subject Law --mode study --out my-law --generate
```

Modes are `review`, `study` and `full`. Override the model with `--model` using a compatible Chat Completions model that supports JSON, temperature and max_completion_tokens. Optional `--rates INPUT OUTPUT` uses rates you supply in USD per million tokens. Estimates exclude retry charges and discounts. See usage.json and editor-review.json under the mode folder. Cache files contain private content. Repeating the command resumes validated work. Unresolved editorial issues and skipped edits need human review. General model outputs vary and do not automatically include independently researched citations.

### Edit without paid API calls

The --brief option creates a local editorial brief containing the transcript, instructions and required JSON fields. An editor can prepare a book manually or use an authorized tool. Use segment numbers for ref. See the book property inside results/edition.json. Provide only the book object to --book.

```sh
python main.py "lecture.m4a" --subject Law --out my-law --book edited-book.json
python main.py --edition results/edition.json --out another-copy
python -m unittest discover -s tests -v
```

Each page is a bounded unit. Shorten or divide sections flagged as too dense. When a different edition already exists, the program writes a separate revision. The source project includes older experiments. The portable archive contains only the maintained code and the reviewed example. Do not redistribute your .env, recordings, caches, or transcript.
