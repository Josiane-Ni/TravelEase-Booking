import { useState } from "react";
import { Link } from "react-router-dom";
import {
  Box,
  Stack,
  Typography,
  TextField,
  Button,
  Rating,
  Card,
  Alert,
  Divider,
} from "@mui/material";
import { RateReview } from "@mui/icons-material";
import { useApi } from "./Common";
import { useApp } from "../context/AppContext";
import { api, errorMessage } from "../services/api";

export function ReviewsSection({ targetType, targetId }) {
  const { user, notify } = useApp();
  const { data, loading, error, reload } = useApi(
    targetType && targetId ? `/reviews?target_type=${targetType}&target_id=${targetId}` : null
  );
  const [rating, setRating] = useState(5);
  const [comment, setComment] = useState("");
  const [submitting, setSubmitting] = useState(false);
  const [submitError, setSubmitError] = useState("");

  const handleSubmit = async (e) => {
    e.preventDefault();
    if (!comment.trim()) return;
    setSubmitting(true);
    setSubmitError("");
    try {
      await api.post("/reviews", {
        target_type: targetType,
        target_id: targetId,
        rating,
        comment: comment.trim(),
      });
      notify("Your review was posted successfully!");
      setComment("");
      await reload();
    } catch (err) {
      setSubmitError(errorMessage(err));
    } finally {
      setSubmitting(false);
    }
  };

  const reviews = data?.data?.reviews || [];
  const avgRating = data?.data?.average_rating;
  const total = data?.data?.total_reviews || 0;

  return (
    <Box sx={{ mt: 5 }}>
      <Stack direction="row" justifyContent="space-between" alignItems="center" mb={2}>
        <Box>
          <Typography variant="h5" fontWeight={800}>
            Traveler Reviews & Ratings
          </Typography>
          <Typography variant="body2" color="text.secondary">
            {total > 0
              ? `${total} customer review${total === 1 ? "" : "s"} · Average rating: ${avgRating} / 5.0`
              : "No reviews yet. Be the first to share your experience!"}
          </Typography>
        </Box>
        {avgRating && (
          <Stack direction="row" spacing={1} alignItems="center">
            <Rating value={Number(avgRating)} precision={0.5} readOnly />
            <Typography variant="h6" fontWeight={800}>
              {avgRating}
            </Typography>
          </Stack>
        )}
      </Stack>

      {/* Review Submission Form if logged in */}
      {user ? (
        <Card variant="outlined" sx={{ p: 2.5, mb: 3, borderRadius: 2 }}>
          <Stack direction="row" spacing={1} alignItems="center" mb={1.5}>
            <RateReview color="primary" fontSize="small" />
            <Typography variant="subtitle1" fontWeight={700}>
              Write a Review
            </Typography>
          </Stack>

          {submitError && (
            <Alert severity="error" sx={{ mb: 2 }}>
              {submitError}
            </Alert>
          )}

          <Box component="form" onSubmit={handleSubmit}>
            <Stack spacing={2}>
              <Stack direction="row" spacing={1} alignItems="center">
                <Typography variant="body2">Your Rating:</Typography>
                <Rating
                  value={rating}
                  onChange={(_, val) => setRating(val || 5)}
                />
              </Stack>
              <TextField
                multiline
                rows={3}
                placeholder="Share details of your experience, service quality, and recommendations for other travelers..."
                value={comment}
                onChange={(e) => setComment(e.target.value)}
                required
                fullWidth
              />
              <Box sx={{ display: "flex", justifyContent: "flex-end" }}>
                <Button
                  type="submit"
                  variant="contained"
                  disabled={submitting || !comment.trim()}
                >
                  {submitting ? "Submitting..." : "Submit Review"}
                </Button>
              </Box>
            </Stack>
          </Box>
        </Card>
      ) : (
        <Alert severity="info" sx={{ mb: 3 }}>
          Please <Link to="/auth/login" style={{ color: "inherit", fontWeight: 700 }}>sign in</Link> to leave a review.
        </Alert>
      )}

      {/* Reviews list */}
      <Stack spacing={2}>
        {reviews.map((rev) => (
          <Card key={rev.id} variant="outlined" sx={{ p: 2, borderRadius: 2 }}>
            <Stack direction="row" justifyContent="space-between" alignItems="center" mb={1}>
              <Box>
                <Typography variant="subtitle2" fontWeight={700}>
                  {rev.user?.name || "Verified Traveler"}
                </Typography>
                <Typography variant="caption" color="text.secondary">
                  {new Date(rev.created_at).toLocaleDateString()}
                </Typography>
              </Box>
              <Rating value={rev.rating} size="small" readOnly />
            </Stack>
            <Typography variant="body2" color="text.secondary">
              {rev.comment}
            </Typography>
          </Card>
        ))}
      </Stack>
    </Box>
  );
}
