import torch
import torch.nn as nn


class LSTMClassifier(nn.Module):
    """Arsitektur LSTM dengan Global Average Pooling (identik dengan Exp3 / AllData)."""

    def __init__(self, input_dim=1, hidden_dim=64, num_layers=1, num_classes=3, dropout=0.2):
        super().__init__()
        self.lstm = nn.LSTM(
            input_dim,
            hidden_dim,
            num_layers,
            batch_first=True,
            dropout=dropout if num_layers > 1 else 0.0,
        )
        self.fc = nn.Linear(hidden_dim, num_classes)

    def forward(self, x):
        out, _ = self.lstm(x)
        out = torch.mean(out, dim=1)
        return self.fc(out)
