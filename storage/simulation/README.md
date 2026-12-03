# Simulation data (never committed)

There is no scanner. In simulation mode (`BIOMETRIC_CAPTURE_MODE=simulation`, the default) the
desk screens read images from this folder. Everything here except this file and `.gitignore` is
ignored by git.

## Layout

```
storage/simulation/
  fingerprint/<person_id>/<position>__<sample>.<ext>   e.g. sim-001/right_index__01.tif
  iris/<person_id>/<position>__<sample>.<ext>          e.g. sim-001/left__01.jpg
```

- Fingerprint positions: `right_` or `left_` followed by `thumb`, `index`, `middle`, `ring`, `little`.
- Iris positions: `left`, `right`.
- `sample`: letters, digits and `-`. A sample starting with `poor` is a poor-quality image.
- Types: PNG, JPEG, BMP, TIFF, up to 8 MB.
- Copy files in. Links that lead outside this folder are ignored.

A person needs at least two fingers and both eyes to be enrolled.

## Quick demo (no research dataset needed)

```sh
sh biometric-spike/fetch-samples.sh
python scripts/prepare_simulation_data.py demo      # needs Pillow
```

| To act out | Pick |
|---|---|
| Enrolment | `demo-001`, the `01` images |
| Genuine | `demo-001`, the `02` images (or `01`) |
| Impostor | `demo-002` |
| Poor quality | a `poor-*` image |

Several demo images are mirrored or rotated copies. They show that the flow works and say nothing
about accuracy.

## Filling it from a real dataset

Download a dataset yourself, then run (Python 3.9+; `--make-poor` also needs Pillow):

```sh
python scripts/prepare_simulation_data.py fvc   --source <path to DB1_B> --make-poor
python scripts/prepare_simulation_data.py casia --source <path to CASIA-Iris-Interval> --make-poor
```

`python scripts/prepare_simulation_data.py --help` lists where to get each dataset, its terms,
and a `manifest` mode for any other dataset.

| Dataset | Modality | Terms (checked 2026-11-29) |
|---|---|---|
| [SOCOFing](https://www.kaggle.com/ruizgara/socofing) | Fingerprint | Noncommercial research only (CC BY-NC-SA 4.0) |
| [FVC2002 set B](http://bias.csr.unibo.it/fvc2002/) | Fingerprint | **Not verified.** Check the download page |
| [CASIA-IrisV4](https://hycasia.github.io/dataset/casia-irisv4) | Iris | Research and educational use; no redistribution; cite it |

All three limit or may limit use. None of them is licensed here for running a real service.

## The three scenarios

| Scenario | What the operator picks |
|---|---|
| Genuine | The same person as enrolled, a different image |
| Impostor | Another person's image |
| Poor quality | A `poor-*` image |

People made from separate fingerprint and iris datasets are **virtual**: the two modalities come
from different real individuals.
